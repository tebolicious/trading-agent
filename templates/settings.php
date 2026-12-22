<?php
$s = TA\Settings::all();
$groups = [
    'Account & markets' => [
        'mode' => ['Mode', 'paper = simulated demo account; exness = orders through the Exness Trader API (check with php bin/exness.php first); mt5 = orders through MetaTrader 5 via the bridge EA - use an MT5 DEMO account first; oanda = OANDA API'],
        'watchlist' => ['Watchlist', 'Comma separated, e.g. EURUSD,GBPUSD,USDJPY,AUDUSD'],
        'timeframes' => ['Timeframes', '15m, 1h, 1d'],
        'starting_balance' => ['Paper starting balance (USD)', 'Used when the paper account is reset'],
        'spread_pips' => ['Assumed spread (pips)', 'Trading cost used in backtests and paper fills'],
    ],
    'Risk (discipline)' => [
        'risk_per_trade_pct' => ['Risk per trade %', 'Hard rule: 0–' . TA\Config::get('max_risk_per_trade_pct', 2) . '%. Pros risk 0.5–1%; the project simulations (php bin/risksim.php) show 10% loses over half the account in about 1 year in 3. At 30% most accounts are wiped out (php bin/risksim.php).'],
        'dynamic_risk' => ['Dynamic risk (0 off / 1 on)', 'On: ignores the fixed % above and sizes each trade between the min and max below. Starts at the min; rises only with proof (strategy live avg R, 10+ trades) and falls in drawdown or after 2 losses in a row.'],
        'risk_min_pct' => ['Dynamic risk min %', 'Floor: unproven strategy or deep drawdown'],
        'risk_max_pct' => ['Dynamic risk max %', 'Ceiling: proven strategy at its equity peak. Never above the config ceiling.'],
        'max_open_risk_pct' => ['Max total open risk %', 'All open trades together, % of balance'],
        'max_daily_loss_pct' => ['Max daily loss %', 'Stop trading for the day after losing this much'],
        'max_open_trades' => ['Max open trades', ''],
        'max_trades_per_day' => ['Max trades per day', 'Prevents over-trading'],
        'max_consecutive_losses' => ['Losing streak pause', 'Consecutive losses that end the day (emotional control)'],
        'min_rr' => ['Minimum reward:risk', 'Game plan: e.g. 1.5 = aim to win 1.5× what you risk'],
        'min_lot_max_risk_pct' => ['Min-lot risk cap %', 'If the risk-based size is below the broker minimum lot, trade the minimum only when it risks at most this % of the balance AND at most 2x the intended risk. 0 = never round up.'],
        'max_leverage' => ['Max leverage', 'Position notional / balance cap (avoid the leverage trap)'],
    ],
    'Edge criteria (learning)' => [
        'opt_min_is_trades' => ['Min in-sample trades', ''],
        'opt_min_oos_trades' => ['Min out-of-sample trades', ''],
        'opt_min_oos_expectancy' => ['Min OOS expectancy (R)', ''],
        'opt_min_oos_pf' => ['Min OOS profit factor', ''],
        'opt_min_wf_t' => ['Min walk-forward t-stat', '1 = worth paper-testing; 2 = unlikely to be luck'],
        'live_review_trades' => ['Live review window (trades)', ''],
        'live_min_expectancy' => ['Retire if live expectancy below (R)', ''],
    ],
];
?>
<form method="post" class="card settings">
  <?= csrf() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="back" value="settings">
  <?php foreach ($groups as $title => $fields): ?>
    <h2><?= h($title) ?></h2>
    <div class="fields">
    <?php foreach ($fields as $k => [$label, $help]): ?>
      <label><span><?= h($label) ?></span>
        <?php if ($k === 'mode'): ?>
          <select name="mode"><option value="paper" <?= $s['mode'] === 'paper' ? 'selected' : '' ?>>paper (demo)</option><option value="exness" <?= $s['mode'] === 'exness' ? 'selected' : '' ?>>exness (Trader API)</option><option value="mt5" <?= $s['mode'] === 'mt5' ? 'selected' : '' ?>>mt5 (Exness via bridge)</option><option value="oanda" <?= $s['mode'] === 'oanda' ? 'selected' : '' ?>>oanda</option></select>
        <?php else: ?>
          <input name="<?= $k ?>" value="<?= h($s[$k]) ?>">
        <?php endif; ?>
        <?php if ($help): ?><small><?= h($help) ?></small><?php endif; ?>
      </label>
    <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  <button class="btn primary">Save settings</button>
</form>
