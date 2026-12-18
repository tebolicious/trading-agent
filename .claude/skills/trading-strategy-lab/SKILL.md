---
name: trading-strategy-lab
description: How to judge, implement and backtest trading strategies in this EDGE trading-agent project (PHP/MySQL). Use when asked whether a strategy wins, to add or test a strategy, to find a winning strategy, to put a strategy on paper trading, or to read backtest / walk-forward results.
---

# Trading strategy lab

## 1. How to judge a strategy (the core rule)

**Win rate alone means nothing.** A strategy that wins only 40–45% of its trades makes
money when its average win is bigger than its average loss.

- Payoff = average win ÷ average loss
- Break-even win rate = 1 ÷ (1 + payoff)
- **Profitable exactly when win rate > break-even win rate.** Equivalently, expectancy
  (average R per trade) > 0.

| Avg win : avg loss | Needs to win | 40–45% win rate is |
|---|---|---|
| 1 : 1 | 50% | losing |
| 1.5 : 1 | 40% | break-even / slight profit |
| 2 : 1 | 33.3% | profitable |
| 3 : 1 | 25% | clearly profitable |

Example: 45 wins × R200 − 55 losses × R100 = +R3,500 over 100 trades (+0.35R per
trade), before costs. Never reject a strategy for a 40% win rate. Never accept one for an
80% win rate. Judge both by expectancy after costs.

Every stats array from `TA\Stats::fromR()` includes `win_rate`, `breakeven_wr`,
`wr_margin` (win rate − break-even), `payoff` and `expectancy_r`. Always report the
win rate together with the break-even win rate.

## 2. When does a strategy count as WINNING

All of these must hold:
1. Expectancy > 0 **after costs** (default spread setting 1.5 pips; gold $0.30).
2. It holds on data not used to choose its rules: a walk-forward replay (`bin/walkforward.php`)
   or fixed published rules over all history (`bin/hypothesis.php`).
3. t-stat ≥ 2, with at least about 50–100 trades. A t-stat between 1 and 2 means
   "promising, not proven": paper-trade it, don't fund it.
4. It is not one lucky setting: neighbouring parameters and other years are also OK.
5. Forward paper trading agrees with the backtest after 50+ trades.

When many strategies or markets are tested, some will look good by luck. Say how many
were tested.

## 3. Commands (run from the project root)

| Task | Command |
|---|---|
| Download candles | `php bin/sync.php [SYMBOL] [5m|15m|1h|1d]` |
| Backtest one strategy on all history | `php bin/backtest.php CLASS SYMBOL TF '{"param":value}'` |
| Walk-forward demo replay | `php bin/walkforward.php --symbols=A,B --classes=X,Y 1h,1d` |
| Same, cost diagnostic (not saved) | `php bin/walkforward.php --spread=0 ...` |
| Fixed-rule research hypotheses | `php bin/hypothesis.php [filter]` |
| Nightly optimizer (activates/retires) | `php bin/optimize.php` |
| Put a strategy on a pinned paper trial | `php bin/trial.php CLASS SYMBOL TF` (`--stop` to end) |

## 4. Adding a strategy

1. Create `src/Strategy/NewName.php` extending `Strategy`: implement `name`, `describe`,
   `defaults`, `grid`, `warmup`, `prepare` (indicators, causal only), `bias` (IDENTIFY) and
   `signal` (PREDICT). `signal` returns `side`, `stop_dist`, `target_dist`, `why` and
   optionally `exit_ts` for a time exit.
2. Register it in `src/Strategy/Registry.php` (`CLASSES`, and `TIMEFRAMES` if limited).
3. No look-ahead: values at bar i may only use bars ≤ i. Higher-timeframe data must use
   `Indicators::htfEma()`, which only sees completed candles.
4. Test it with `bin/backtest.php`, then `bin/walkforward.php`, and report win rate vs
   break-even win rate, expectancy, t-stat, and gross vs net of costs.

## 5. Risk rule (position sizing)

**Risk per trade is capped at 2% (hard rule in code). The default is 0.5%.**

Even a winning strategy loses the account if it bets too much per trade. Losing streaks
are normal: a 44% win-rate strategy often loses 5–6 times in a row, and recovering
needs far more than the drop (−50% needs +100%). Simulation on USDJPY London breakout
(+0.12R/trade, 44% wins, R2,000, 12 months, 10,000 runs, `php bin/risksim.php`):

| Risk/trade | Typical end | Bad year (1 in 10) | Lose >50% | Wiped out |
|---|---|---|---|---|
| 0.5% | R2,121 | R1,968 | 0% | 0% |
| 2% | R2,487 | R1,853 | 0% | 0% |
| 10% | R3,476 | R844 | 35% | 1% |
| 30% | R312 | R5 | 90% | 64% |

Rules:
- Risk 0.5–1% per trade; never above `max_risk_per_trade_pct` in `config/config.php` (2).
  `Settings::set` refuses higher values and `RiskManager` clamps to the ceiling anyway.
- Grow the account by adding money after a proven record, not by raising risk.
- Keep total open risk ≤ 2% (max open trades × risk per trade) and a 2% daily loss limit.
- If the user asks for high risk, show `bin/risksim.php` output and explain. Do not raise
  the ceiling unless the user explicitly asks to change the config rule itself after
  seeing the numbers.

## 6. Safety rules

- Paper first. Live money needs `allow_live_money => true` in `config/config.php`. Never
  change that without the user explicitly asking.
- Risk settings (dashboard → Settings) are the user's game plan. Change them only when asked.
- Report results honestly, including failures. Never call a strategy "winning" without section 2.
