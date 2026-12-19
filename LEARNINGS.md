# What the markets taught us, and what to implement

Written 2026-12-18 from the first week on the Exness demo account (11001327451) and the walk-forwards run on
Exness prices. Numbers are R = multiples of the risk taken per trade. "t" is the t-statistic (>= 2 and 50+ trades
is the bar for "proven"; below that it is "promising, not proven").

## What we learned

**The edge is small, and mostly unproven**
- USDJPY London breakout (1h, the only strategy trading FX): +0.05R to +0.12R per trade, t +0.9 to +1.5. Positive but
  within what luck can produce. Needs the forward demo trades to confirm.
- Gold daily strategies (EmaTrendPullback t +3.89, DonchianBreakout +0.51R t +1.64) are the best numbers, but on
  27-28 trades over 3.5 years. Too few trades to trust.
- Gold 1h and 5m: nothing holds. Donchian 1h looked like t +2.2 on Yahoo data and fell to +1.06 on Exness spot prices.
  SilverBullet 5m lost out of sample (-0.065R, t -1.39). Both are pinned off.
- EURUSD / GBPUSD / AUDUSD on daily bars: no edge (24 strategy/pair combinations tested, none reached t 2;
  combined replay lost 33%). Short timeframes (5m/15m) lose after costs.

**The tools can fool us**
- The optimizer's own "OOS" numbers are far more optimistic than the walk-forward: SilverBullet "OOS +0.51R" became
  -0.065R; retired ones showed +0.4R and walked forward at +0.08R. Cause: 20-45 OOS trades is too few.
- The data source changes the answer. Yahoo gold is the GC=F futures contract; Exness gold is spot (about 21 USD
  apart). FX matches within half a pip. Test and trade on the same prices.
- Testing many things produces lucky winners. Say how many were tested before believing any single result.

**How the real system behaves**
- Only one trade in the first days (USDJPY SELL, +2.79R, hit its target). "Running" with no trades is normal: the
  strategies act on closed hourly/daily bars.
- A gold SELL setup was skipped at 16:34 UTC because the candle was 34 minutes old (limit 15). Data outages (Yahoo DNS
  failures, Exness 503s) can cost setups.
- Exness facts: only accounts on the "Exness" platform can use the Trader API (not MT4/MT5); candle history is limited
  to 2 requests/second; deal history comes back as `items[].deal`.

## ACY "Top 5 strategies" article, tested 2026-12-18

Of its five, three were new enough to build (the rest already exist here, are vague, or cannot be tested):
`FibTrendPullback`, `BandMeanReversion`, `VolumeBreakoutRetest`. Scalping needs order flow (DOM) we do not have, and
the article's "smart money" section gives no rules (we already have LiquiditySweep and SilverBullet).
Walk-forward on Exness prices, 27 symbol/timeframe combinations (USDJPY, XAUUSD, EURUSD, GBPUSD, AUDUSD):
**none passed.** Significantly negative: VolumeBreakoutRetest USDJPY 1h (t -2.43) and AUDUSD 1h (t -2.86). Combined
replay -99% on 1h. The two "positives" are noise: BandMeanReversion USDJPY 1d (+1.0R on 13 trades, t +1.3) and AUDUSD 1h
(+0.07R, t +0.5). The three classes are kept in `Registry::RESEARCH_ONLY`, so the live optimizer never activates them.
The article's own claims (win rates, "most profitable") are marketing, not evidence.

## Our own combination: trend-aligned London breakout (2026-12-18)

`TrendLondonBreakout` = the London open breakout, taken only when it agrees with the daily trend (last completed daily
close vs a rising/falling daily EMA). One tunable number (EMA 20 or 50), chosen before testing. Registered in
`RESEARCH_ONLY`. Plain LondonBreakout with the live parameters is the comparison. 21 tests in total (7 market/timeframe
cases x plain / EMA50 / EMA20).
- The filter improved expectancy in 6 of 7 cases, e.g. USDJPY 1h +0.06R -> +0.12R (EMA50) / +0.14R (EMA20, t +2.06),
  EURUSD 1h -0.01R -> +0.08R, USDJPY 15m +0.08R -> +0.26R (t +2.32, 74 trades). Gold 1h got worse (+0.05R -> +0.01R).
- On the three FX pairs where the base parameters were never tuned (EURUSD, GBPUSD, AUDUSD, 775 trades): +0.03R to
  +0.04R per trade, t +0.9 to +1.1, versus -0.01R for the plain strategy. Real but small, and not significant.
- Weak points: first half of the history is about zero (e.g. USDJPY -0.01R, then +0.24R), so the edge looks recent;
  the base parameters were tuned on USDJPY; with 21 tests a t of 2 is expected by luck; about 35 trades a year per market.
- The standard walk-forward cannot judge it: 8-month training windows hold too few trades, so almost no folds activate.
- Verdict: promising, not proven. Worth a forward demo trial, not worth more filters (each extra filter we test makes
  the result less believable).

## The proposed "daily momentum scalper" (5m, EURUSD/GBPUSD/USDJPY), tested 2026-12-18

Built exactly as specified in `SessionRetestScalper` (Asian-range break on a 5m close, retest, RSI + 5m EMA + 15m EMA
confirmation, stop beyond the retest swing, 1.5R target, out by the end of the NY morning, both directions). Nothing was
tuned. Two years of Exness 5m candles, 922 trades pooled:
- Trades per day across the three pairs: **1.8** (the proposal's target was 3-10).
- Win rate **38%**; it needs 46% at the Exness quoted spreads (51% at the project's conservative 1.5 pips).
- Net expectancy **-0.17R** per trade, profit factor 0.72, t -4.9. Maximum drawdown 55% at 0.5% risk (target was < 8%).
- Even with zero costs it is -0.05R (t -1.2): there is no edge before costs, and the spread then costs roughly 0.12R
  per trade because a 5-minute stop is only a few pips.
- Same direction as the research the proposal cited: the 2022 paper found modest costs erase currency technical-rule
  profits. The proposal's "targets" table is a wish list, not a result.
- An "adaptive intelligence engine" is not worth building on top of this: it can only choose between configurations
  that have an edge, and adding switches adds ways to overfit. Parked.

## Crypto (BTCUSD, ETHUSD on Exness), tested 2026-12-19

Both trade 24/7 on the Exness demo account (spread about 0.014% BTC, 0.064% ETH). Walk-forward on 6 years of Exness
candles, 13 market-neutral strategies, daily and hourly, costs 0.02% (BTC) / 0.08% (ETH) of price at entry:
- **Nothing passed.** Best t-stats: DonchianBreakout ETH 1h +1.67 (762 trades, +0.10R), EmaCross BTC 1h +1.61
  (353 trades, +0.15R), DonchianBreakout BTC 1d +1.09 (32 trades). The bar is t >= 2 with 50+ trades.
- Demo replay of everything together: -88.6% over 5.5 years (daily only +57% on t +1.32, hourly -37%).
- Many rows lose outright (BandMeanReversion BTC 1h -0.50R, t -4.6); several FX-style strategies make no crypto trades.
- Swap cost on longs and the account size (0.01 BTC is about $470 of exposure on a ~$515 account) make it harder still.
- Decision: crypto is NOT added. The cost model was reverted. Re-test when there is a new idea, not by retuning these.

### Crypto proposal: trend pullback, breakout-retest and range strategies (tested 2026-12-19)

Built exactly as pasted (1h EMA50/200 trend with 15m EMA20 pullback, RSI, MACD and volume; 20-bar volume breakout and
retest; ADX < 20 range trading; 1.5 ATR stop, 2R target), nothing tuned, 2 years of Exness 15m candles, BTCUSD + ETHUSD,
cost 0.02% / 0.08% of price. Results (pooled, net of costs):
- A trend pullback: 3,473 trades, win 35% (needs 37%), -0.04R, t -1.8. Long-only (spot) -0.07R, t -2.1. Gross it is +0.05R.
- B breakout + retest: 1,573 trades, win 34% (needs 38%), -0.08R, t -2.6. BTC alone +0.07R (t +1.2), ETH -0.17R (t -4.4).
- C range trading: 751 trades, win 25% (needs 31%), -0.19R, t -3.5. Loses even with zero costs.
- The proposal's own acceptance targets (win rate above 45%, profit factor above 1.3) are far from these results.
- Crypto code was reverted; the strategy files are kept outside the repo (scratchpad/crypto-research) for a re-run.

## To implement (in suggested order)

1. **Collect 50+ demo trades** on the 3 active strategies before changing anything. Compare their real win rate and
   expectancy with the walk-forward numbers (use `deploy/pull-db.sh` and `bin/trialreport.php`).
2. **Raise the bar for activation.** `opt_min_wf_t` is 1.0 and `opt_min_oos_trades` is 10, which let weak strategies go
   live. Move toward t >= 1.5 and 30+ OOS trades, and report how many combinations were tested.
3. **Optimize on Exness prices.** The optimizer reads the `candles` table (mostly Yahoo history). Import Exness history
   into it for every watchlist symbol and verify the gold join (never verified).
4. **Alerts.** Point an uptime monitor at `https://trading.goonline.co.za/health.php` (503 = agent stopped). Consider a
   daily summary of cycles, signals and skipped setups.
5. **Catch-up for stale signals.** Decide whether a setup that is late because of an outage should be taken, skipped
   or logged for review; today it is only skipped.
6. **Database migrations in the pipeline.** `schema.sql` only loads into an empty database; new tables/columns will not
   reach the server. Use `CREATE TABLE IF NOT EXISTS` in code or add a migration step to `server-deploy.sh`.
7. **Find what keeps flipping `mode` to `paper`** on the laptop (it happened several times for about a minute; nothing in
   the agent code does it). Check the server for the same.
8. **Credentials hygiene.** Replace the Exness key that was pasted into chat with a new one restricted to the server IP
   (156.38.215.58), then delete the old one.
9. **More testing is not the next step.** After 24 untested-looking combinations found nothing, the evidence we need is
   forward trades, not more backtests.
