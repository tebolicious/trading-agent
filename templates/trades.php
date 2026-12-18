<?php
$trades = TA\Db::all("SELECT t.*, s.class FROM trades t LEFT JOIN strategies s ON s.id=t.strategy_id WHERE t.mode=? ORDER BY t.opened_at DESC LIMIT 300", [$mode]);
?>
<section class="card">
  <div class="card-head">
    <h2>Trade log (<?= h($mode) ?>)</h2>
    <?php if ($mode === 'paper'): ?>
    <form method="post" onsubmit="return confirm('Delete all paper trades and reset the demo balance?')"><?= csrf() ?><input type="hidden" name="action" value="reset_paper"><input type="hidden" name="back" value="trades"><button class="btn small danger">Reset paper account</button></form>
    <?php endif; ?>
  </div>
  <?php if (!$trades): ?><p class="empty">No trades yet.</p><?php else: ?>
  <table>
    <tr><th>#</th><th>Opened</th><th>Market</th><th>Side</th><th>Strategy</th><th class="num">Entry</th><th class="num">Exit</th><th>Result</th><th class="num">P&amp;L</th><th class="num">R</th></tr>
    <?php foreach ($trades as $t): ?>
    <tr>
      <td><?= $t['id'] ?></td><td><?= when($t['opened_at']) ?></td>
      <td><?= h($t['symbol']) ?> <span class="muted"><?= h($t['timeframe']) ?></span></td>
      <td><span class="side <?= $t['side'] ?>"><?= strtoupper($t['side']) ?></span></td>
      <td><?= h($t['class'] ?? '–') ?></td>
      <td class="num"><?= (float) $t['entry_price'] ?></td><td class="num"><?= $t['exit_price'] !== null ? (float) $t['exit_price'] : '–' ?></td>
      <td><?= h($t['status'] === 'open' ? 'open' : $t['exit_reason']) ?></td>
      <td class="num <?= (float) $t['pnl'] >= 0 ? 'pos' : 'neg' ?>"><?= $t['pnl'] !== null ? money($t['pnl']) : '–' ?></td>
      <td class="num"><?= rfmt($t['r_multiple']) ?></td>
    </tr>
    <?php if ($t['thesis']): ?><tr class="thesis"><td></td><td colspan="9"><pre><?= h($t['thesis']) ?></pre></td></tr><?php endif; ?>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>
