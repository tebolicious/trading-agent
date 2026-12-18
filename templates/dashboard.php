<?php
$closed = TA\Db::all("SELECT closed_at, pnl, r_multiple FROM trades WHERE mode=? AND status='closed' ORDER BY closed_at", [$mode]);
$stats = TA\Stats::fromR(array_map('floatval', array_column($closed, 'r_multiple')), TA\Settings::float('risk_per_trade_pct'));
$netPnl = array_sum(array_map('floatval', array_column($closed, 'pnl')));
$open = TA\Db::all("SELECT t.*, s.class FROM trades t LEFT JOIN strategies s ON s.id=t.strategy_id WHERE t.mode=? AND t.status='open' ORDER BY opened_at DESC", [$mode]);
$journal = TA\Db::all("SELECT * FROM journal WHERE level<>'debug' ORDER BY id DESC LIMIT 15");
$activeCount = (int) TA\Db::value("SELECT COUNT(*) FROM strategies WHERE status='active' AND enabled=1");
$lastCycle = TA\Db::value("SELECT MAX(created_at) FROM journal WHERE stage='system' AND message LIKE 'Agent cycle start%'");

// Equity curve
$start = $balance !== null ? $balance - $netPnl : TA\Settings::float('starting_balance');
$pts = [[0, $start]];
$eq = $start;
foreach ($closed as $k => $t) {
    $eq += (float) $t['pnl'];
    $pts[] = [$k + 1, $eq];
}
$bridge = TA\Broker\Mt5Bridge::state();
$spreads = $bridge ? TA\Broker\Mt5Bridge::spreads() : [];
?>
<?php if ($bridge || $mode === 'mt5'): $on = TA\Broker\Mt5Bridge::online($bridge); $acc = $bridge['account'] ?? []; ?>
<section class="card">
  <div class="card-head"><h2>MetaTrader 5 bridge</h2>
    <span class="status <?= $on ? 'active' : 'retired' ?>"><?= $on ? 'online' : 'offline' ?></span></div>
  <?php if ($bridge): ?>
  <p class="muted">
    Account <?= h((string) ($acc['login'] ?? '?')) ?> on <?= h($acc['server'] ?? '?') ?> ·
    <b class="<?= TA\Broker\Mt5Bridge::isReal($bridge) ? 'neg' : 'pos' ?>"><?= TA\Broker\Mt5Bridge::isReal($bridge) ? 'REAL MONEY' : 'demo' ?></b> ·
    balance <?= money((float) ($acc['balance'] ?? 0)) ?> <?= h($acc['currency'] ?? '') ?> ·
    last report <?= $bridge['last_seen'] ? h(gmdate('Y-m-d H:i:s', $bridge['last_seen'])) . ' UTC' : 'never' ?>
    <?php if (($acc['currency'] ?? 'USD') !== 'USD'): ?><br><b class="neg">Account currency must be USD.</b><?php endif; ?>
  </p>
  <?php if ($spreads): ?>
  <table><tr><th>Symbol</th><th class="num">Avg spread (7 days)</th><th class="num">Median</th><th class="num">Samples</th></tr>
    <?php foreach ($spreads as $sym => $sp): ?>
    <tr><td><?= h($sym) ?></td><td class="num"><?= number_format($sp['avg'], 2) ?> pips</td><td class="num"><?= number_format($sp['median'], 2) ?></td><td class="num"><?= $sp['samples'] ?></td></tr>
    <?php endforeach; ?></table>
  <p class="muted">Gold spreads are in $0.10 steps. Backtests assume <?= h(TA\Settings::get('spread_pips')) ?> pips: run <code>php bin/spreads.php</code> to re-test at the real cost.</p>
  <?php endif; ?>
  <?php else: ?>
  <p class="muted">No report from the EA yet. See README → "Exness / MetaTrader 5".</p>
  <?php endif; ?>
</section>
<?php endif; ?>
<section class="tiles">
  <div class="tile"><span>Balance</span><b><?= $balance === null ? '–' : money($balance) ?></b><small><?= $mode === 'paper' ? 'demo account' : ($mode === 'mt5' ? 'MT5 (' . h($bridge['account']['company'] ?? '?') . ')' : ($mode === 'exness' ? 'Exness API' : 'OANDA')) ?></small></div>
  <div class="tile"><span>Net P&amp;L</span><b class="<?= $netPnl >= 0 ? 'pos' : 'neg' ?>"><?= money($netPnl) ?></b><small><?= $stats['trades'] ?> closed trades</small></div>
  <div class="tile"><span>Win rate</span><b><?= $stats['trades'] ? number_format($stats['win_rate'], 0) . '%' : '–' ?></b><small><?= $stats['wins'] ?>W / <?= $stats['losses'] ?>L</small></div>
  <div class="tile"><span>Expectancy</span><b class="<?= $stats['expectancy_r'] >= 0 ? 'pos' : 'neg' ?>"><?= $stats['trades'] ? rfmt($stats['expectancy_r']) : '–' ?></b><small>per trade</small></div>
  <div class="tile"><span>Profit factor</span><b><?= $stats['trades'] ? number_format($stats['profit_factor'], 2) : '–' ?></b><small>gross win / gross loss</small></div>
  <div class="tile"><span>Max drawdown</span><b><?= $stats['trades'] ? number_format($stats['max_dd_r'], 1) . 'R' : '–' ?></b><small>worst streak <?= $stats['max_losing_streak'] ?></small></div>
</section>

<section class="grid2">
  <div class="card">
    <div class="card-head"><h2>Equity curve</h2><span class="muted">closed trades, <?= h($mode) ?></span></div>
    <?php if (count($pts) < 2): ?>
      <p class="empty">No closed trades yet. The agent only trades when an active strategy's setup appears and every risk rule passes.</p>
    <?php else:
        $w = 640; $hgt = 200; $pad = 8;
        $ys = array_column($pts, 1); $min = min($ys); $max = max($ys); $span = max($max - $min, 1e-9);
        $nx = count($pts) - 1;
        $path = '';
        foreach ($pts as [$x, $y]) {
            $px = $pad + ($w - 2 * $pad) * $x / $nx;
            $py = $pad + ($hgt - 2 * $pad) * (1 - ($y - $min) / $span);
            $path .= ($path === '' ? 'M' : 'L') . round($px, 1) . ' ' . round($py, 1);
        }
        $baseY = $pad + ($hgt - 2 * $pad) * (1 - ($start - $min) / $span);
    ?>
      <svg viewBox="0 0 <?= $w ?> <?= $hgt ?>" class="equity" preserveAspectRatio="none" role="img" aria-label="Equity curve">
        <line x1="0" x2="<?= $w ?>" y1="<?= round($baseY, 1) ?>" y2="<?= round($baseY, 1) ?>" class="base"/>
        <path d="<?= $path ?>" class="line <?= $eq >= $start ? 'up' : 'down' ?>"/>
      </svg>
      <div class="axis"><span><?= money($min) ?></span><span><?= money($max) ?></span></div>
    <?php endif; ?>
  </div>

  <div class="card">
    <div class="card-head"><h2>Agent</h2></div>
    <dl class="kv">
      <dt>Active strategies</dt><dd><?= $activeCount ?> <a href="?page=strategies">view</a></dd>
      <dt>Last cycle</dt><dd><?= $lastCycle ? h($lastCycle) . ' UTC' : 'never (set up cron)' ?></dd>
      <dt>Market</dt><dd><?= TA\Market::isOpen() ? 'open' : 'closed (weekend)' ?></dd>
      <dt>Risk / trade</dt><dd><?= h(TA\Settings::get('risk_per_trade_pct')) ?>% · max <?= h(TA\Settings::get('max_open_trades')) ?> open · daily stop <?= h(TA\Settings::get('max_daily_loss_pct')) ?>%</dd>
    </dl>
    <div class="actions">
      <form method="post"><?= csrf() ?><input type="hidden" name="action" value="run_agent"><button class="btn">Run IPDE cycle now</button></form>
      <form method="post" onsubmit="this.querySelector('button').textContent='Optimizing… (≈30s)'"><?= csrf() ?><input type="hidden" name="action" value="run_optimizer"><input type="hidden" name="back" value="strategies"><button class="btn">Find edge (optimize)</button></form>
    </div>
  </div>
</section>

<section class="card">
  <div class="card-head"><h2>Open trades</h2></div>
  <?php if (!$open): ?><p class="empty">No open trades.</p><?php else: ?>
  <table>
    <tr><th>#</th><th>Market</th><th>Side</th><th>Strategy</th><th class="num">Units</th><th class="num">Entry</th><th class="num">Stop</th><th class="num">Target</th><th class="num">Risk</th><th>Opened</th><th></th></tr>
    <?php foreach ($open as $t): ?>
    <tr>
      <td><?= $t['id'] ?></td><td><?= h($t['symbol']) ?> <span class="muted"><?= h($t['timeframe']) ?></span></td>
      <td><span class="side <?= $t['side'] ?>"><?= strtoupper($t['side']) ?></span></td><td><?= h($t['class'] ?? '–') ?></td>
      <td class="num"><?= number_format((float) $t['units']) ?></td><td class="num"><?= (float) $t['entry_price'] ?></td>
      <td class="num"><?= (float) $t['stop_loss'] ?></td><td class="num"><?= (float) $t['take_profit'] ?></td><td class="num"><?= money($t['risk_amount']) ?></td>
      <td><?= when($t['opened_at']) ?></td>
      <td><form method="post" onsubmit="return confirm('Close this trade at market?')"><?= csrf() ?><input type="hidden" name="action" value="close_trade"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button class="btn small">Close</button></form></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h2>Recent decisions</h2><a href="?page=journal">full journal</a></div>
  <?php require TA_ROOT . '/templates/_journal_rows.php'; ?>
</section>
