<?php
$rows = TA\Db::all("SELECT * FROM strategies ORDER BY FIELD(status,'active','candidate','retired'), oos_expectancy DESC");
$live = [];
foreach (TA\Db::all("SELECT strategy_id, r_multiple FROM trades WHERE status='closed' AND mode=?", [$mode]) as $t) {
    $live[$t['strategy_id']][] = (float) $t['r_multiple'];
}
$blocks = [];
foreach (TA\Db::all("SELECT name, value FROM settings WHERE name LIKE 'size\\_block\\_%'") as $b) {
    $blocks[(int) substr($b['name'], 11)] = json_decode($b['value'], true);
}
$runId = TA\Db::value('SELECT MAX(run_id) FROM backtests');
$tests = $runId ? TA\Db::all("SELECT * FROM backtests WHERE run_id=? AND sample='out' ORDER BY selected DESC, expectancy_r DESC", [$runId]) : [];
?>
<section class="card">
  <div class="card-head">
    <h2>Strategies</h2>
    <form method="post" onsubmit="this.querySelector('button').textContent='Optimizing… (≈30s)'"><?= csrf() ?><input type="hidden" name="action" value="run_optimizer"><input type="hidden" name="back" value="strategies"><button class="btn">Find edge (optimize)</button></form>
  </div>
  <p class="muted">Each strategy is tuned on the first 70% of history and must show an edge on both periods (in-sample expectancy ≥ the same minimum), and on the last 30% it has never seen:
    ≥ <?= h(TA\Settings::get('opt_min_oos_trades')) ?> trades, expectancy ≥ <?= h(TA\Settings::get('opt_min_oos_expectancy')) ?>R, profit factor ≥ <?= h(TA\Settings::get('opt_min_oos_pf')) ?>.
    Live strategies are retired automatically if their last <?= h(TA\Settings::get('live_review_trades')) ?> real trades fall below <?= h(TA\Settings::get('live_min_expectancy')) ?>R.</p>
  <?php if (!$rows): ?><p class="empty">No strategies yet. Click <b>Find edge</b> (needs candle data: <code>php bin/sync.php</code>).</p><?php else: ?>
  <table>
    <tr><th>Strategy</th><th>Market</th><th>Status</th><th class="num">OOS trades</th><th class="num">OOS win</th><th class="num">OOS expectancy</th><th class="num">Live trades</th><th class="num">Live exp.</th><th>Parameters</th><th></th></tr>
    <?php foreach ($rows as $s):
        $cls = TA\Strategy\Registry::CLASSES[$s['class']] ?? null;
        $ls = isset($live[$s['id']]) ? TA\Stats::fromR($live[$s['id']]) : null; ?>
    <tr class="<?= $s['enabled'] ? '' : 'dim' ?>">
      <td><b><?= h($cls ? $cls::name() : $s['class']) ?></b><div class="muted small"><?= h($s['notes']) ?></div>
        <?php if ($s['status'] === 'active' && isset($blocks[$s['id']])): ?><div class="small neg">Blocked by account size (<?= gmdate('Y-m-d H:i', (int) $blocks[$s['id']]['ts']) ?> UTC): <?= h($blocks[$s['id']]['reason']) ?></div><?php endif; ?></td>
      <td><?= h($s['symbol']) ?> <span class="muted"><?= h($s['timeframe']) ?></span></td>
      <td><span class="status <?= h($s['status']) ?>"><?= h($s['status']) ?></span><?= $s['pinned'] ? ' <span class="status trial">forward trial</span>' : '' ?><?= $s['enabled'] ? '' : ' <span class="muted">(off)</span>' ?></td>
      <td class="num"><?= h($s['oos_trades']) ?></td>
      <td class="num"><?= $s['oos_win_rate'] !== null ? number_format((float) $s['oos_win_rate'], 0) . '%' : '–' ?></td>
      <td class="num"><?= rfmt($s['oos_expectancy']) ?></td>
      <td class="num"><?= $ls ? $ls['trades'] : 0 ?></td>
      <td class="num"><?= $ls ? rfmt($ls['expectancy_r']) : '–' ?></td>
      <td class="params"><?= h(implode(' ', array_map(fn ($k, $v) => "$k=$v", array_keys(json_decode($s['params'], true)), json_decode($s['params'], true)))) ?></td>
      <td><form method="post"><?= csrf() ?><input type="hidden" name="action" value="toggle_strategy"><input type="hidden" name="back" value="strategies"><input type="hidden" name="id" value="<?= $s['id'] ?>"><button class="btn small"><?= $s['enabled'] ? 'Disable' : 'Enable' ?></button></form></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h2>Last optimizer run — out-of-sample finalists</h2><span class="muted"><?= h($runId ?? '') ?></span></div>
  <?php if (!$tests): ?><p class="empty">No finalists. Either the optimizer has not run, or no parameter set had an in-sample edge (that is a valid answer: no edge = no trade).</p><?php else: ?>
  <table>
    <tr><th>Strategy</th><th>Market</th><th>Test period</th><th class="num">Trades</th><th class="num">Win</th><th class="num">Avg win</th><th class="num">Avg loss</th><th class="num">Expectancy</th><th class="num">PF</th><th class="num">Max DD</th><th></th></tr>
    <?php foreach ($tests as $b): ?>
    <tr class="<?= $b['selected'] ? 'sel' : '' ?>">
      <td><?= h($b['class']) ?></td><td><?= h($b['symbol']) ?> <span class="muted"><?= h($b['timeframe']) ?></span></td>
      <td class="small"><?= gmdate('Y-m-d', (int) $b['period_from']) ?> → <?= gmdate('Y-m-d', (int) $b['period_to']) ?></td>
      <td class="num"><?= $b['trades'] ?></td><td class="num"><?= number_format((float) $b['win_rate'], 0) ?>%</td>
      <td class="num"><?= rfmt($b['avg_win_r']) ?></td><td class="num"><?= rfmt($b['avg_loss_r']) ?></td>
      <td class="num <?= $b['expectancy_r'] >= 0 ? 'pos' : 'neg' ?>"><?= rfmt($b['expectancy_r']) ?></td>
      <td class="num"><?= number_format((float) $b['profit_factor'], 2) ?></td><td class="num"><?= number_format((float) $b['max_dd_r'], 1) ?>R</td>
      <td><?= $b['selected'] ? '<span class="status active">chosen</span> ' : '' ?><a class="btn small" href="?page=backtest&amp;id=<?= (int) $b['id'] ?>">View trades</a></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>
