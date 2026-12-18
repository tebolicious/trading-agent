<?php
$b = TA\Db::one('SELECT * FROM backtests WHERE id = ?', [(int) ($_GET['id'] ?? 0)]);
if (!$b): ?>
<section class="card"><p class="empty">No such backtest result. <a href="?page=strategies">Back to strategies</a></p></section>
<?php return; endif;
$cls = TA\Strategy\Registry::CLASSES[$b['class']] ?? null;
$g = TA\BacktestTrades::generate($b);
$active = TA\Db::one("SELECT status, enabled, pinned FROM strategies WHERE class=? AND symbol=? AND timeframe=? AND status='active'", [$b['class'], $b['symbol'], $b['timeframe']]);
$cum = 0.0;
$sast = fn (int $ts): string => gmdate('H:i', $ts + 7200);
?>
<section class="card">
  <div class="card-head">
    <h2><?= h($cls ? $cls::name() : $b['class']) ?> · <?= h($b['symbol']) ?> <span class="muted"><?= h($b['timeframe']) ?></span></h2>
    <span>
      <a class="btn small" href="?page=backtest&amp;id=<?= (int) $b['id'] ?>&amp;csv=1">Download CSV</a>
      <a class="btn small" href="?page=strategies">Back</a>
    </span>
  </div>
  <p class="muted">
    This is a <b>simulated test result</b> from the optimizer (<?= $b['sample'] === 'out' ? 'out-of-sample: the part of history the settings were NOT chosen on' : ($b['sample'] === 'in' ? 'in-sample: the part the settings were chosen on' : 'full history') ?>), not live trading.
    <?= $active ? 'A strategy with this class, market and timeframe is active.' : 'No strategy with this class, market and timeframe is active: finalists must also pass the walk-forward test before the agent trades them.' ?>
  </p>
  <p class="small">Period <?= gmdate('Y-m-d', (int) $b['period_from']) ?> → <?= gmdate('Y-m-d', (int) $b['period_to']) ?> (UTC) ·
    parameters: <code><?= h(implode(' ', array_map(fn ($k, $v) => "$k=$v", array_keys(json_decode($b['params'], true)), json_decode($b['params'], true)))) ?></code></p>
  <p>
    <b><?= (int) $g['stats']['trades'] ?></b> trades · win rate <b><?= number_format((float) $g['stats']['win_rate'], 1) ?>%</b>
    (break-even <?= number_format((float) $g['stats']['breakeven_wr'], 1) ?>%) · expectancy <b><?= rfmt($g['stats']['expectancy_r']) ?></b> ·
    net <b><?= rfmt($g['stats']['net_r']) ?></b> · profit factor <?= number_format((float) $g['stats']['profit_factor'], 2) ?> · max drawdown <?= number_format((float) $g['stats']['max_dd_r'], 1) ?>R
  </p>
  <?php if (!$g['matches']): ?><p class="flash err">Rebuilt <?= (int) $g['stats']['trades'] ?> trades but the stored result counted <?= (int) $b['trades'] ?>: the candle data has changed since that run, so some trades differ.</p><?php endif; ?>
  <p class="muted small">Times are UTC (the same clock as Exness MT5 charts); the SAST column is UTC+2. Prices are mid prices; the entry already includes the assumed spread (<?= h(TA\Settings::get('spread_pips')) ?> pips). 1R = the distance from entry to the stop.</p>
  <table>
    <tr><th class="num">#</th><th>Entered (UTC)</th><th>SAST</th><th>Side</th><th class="num">Entry</th><th class="num">Stop</th><th class="num">Target</th><th>Exited (UTC)</th><th class="num">Exit</th><th>How</th><th class="num">Result</th><th class="num">Running</th></tr>
    <?php foreach ($g['trades'] as $k => $t): $cum += $t['r']; ?>
    <tr>
      <td class="num"><?= $k + 1 ?></td>
      <td><?= gmdate('Y-m-d H:i', $t['entry_ts']) ?></td><td class="muted"><?= $sast($t['entry_ts']) ?></td>
      <td><?= h($t['side']) ?></td>
      <td class="num"><?= h(rtrim(rtrim(number_format($t['entry'], 5, '.', ''), '0'), '.')) ?></td>
      <td class="num"><?= h(rtrim(rtrim(number_format($t['stop'], 5, '.', ''), '0'), '.')) ?></td>
      <td class="num"><?= h(rtrim(rtrim(number_format($t['target'], 5, '.', ''), '0'), '.')) ?></td>
      <td><?= gmdate('Y-m-d H:i', $t['exit_ts']) ?></td>
      <td class="num"><?= h(rtrim(rtrim(number_format($t['exit'], 5, '.', ''), '0'), '.')) ?></td>
      <td><?= h($t['reason']) ?></td>
      <td class="num <?= $t['r'] >= 0 ? 'pos' : 'neg' ?>"><?= rfmt($t['r']) ?></td>
      <td class="num"><?= rfmt($cum) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
</section>
