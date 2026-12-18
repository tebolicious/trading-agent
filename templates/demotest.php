<?php
$rep = TA\Db::one("SELECT * FROM reports WHERE kind='walkforward' ORDER BY id DESC LIMIT 1");
$data = $rep ? json_decode($rep['content'], true) : null;
$verdict = function (array $st): array {
    if ($st['trades'] < 30) {
        return ['too few trades', 'muted'];
    }
    if ($st['expectancy_r'] > 0 && $st['t_stat'] >= 2) {
        return ['EDGE (significant)', 'pos'];
    }
    if ($st['expectancy_r'] > 0) {
        return ['positive, not proven', 'warn'];
    }
    return ['no edge', 'neg'];
};
?>
<section class="card">
  <div class="card-head"><h2>Demo test — walk-forward replay</h2><span class="muted"><?= $rep ? h($rep['created_at']) . ' UTC' : '' ?></span></div>
  <p class="muted">The agent goes through history one window at a time: it picks parameters using <b>only the past</b>, then trades the next window it has never seen, on a demo account with every risk rule on.
    Every trade below is out-of-sample. <b>t-stat ≥ 2</b> means the result is unlikely to be luck. Run with <code>php bin/walkforward.php</code>.</p>
  <?php if (!$data): ?><p class="empty">No demo test yet. Run <code>php bin/walkforward.php</code>.</p><?php else: ?>

  <h3>Demo account results ($<?= number_format((float) $data['replays']['all']['start']) ?> start)</h3>
  <table>
    <tr><th>Portfolio</th><th class="num">Years</th><th class="num">Trades</th><th class="num">Win</th><th class="num">Expectancy</th><th class="num">t-stat</th><th class="num">End balance</th><th class="num">Per year</th><th class="num">Max DD</th><th class="num">Green months</th><th>Verdict</th></tr>
    <?php foreach ($data['replays'] as $name => $p): $st = $p['stats']; [$v, $vc] = $verdict($st); ?>
    <tr>
      <td><b><?= $name === 'all' ? 'All strategies' : h($name) ?></b></td>
      <td class="num"><?= number_format($p['years'], 1) ?></td><td class="num"><?= $st['trades'] ?></td>
      <td class="num"><?= number_format($st['win_rate'], 0) ?>%</td>
      <td class="num <?= $st['expectancy_r'] >= 0 ? 'pos' : 'neg' ?>"><?= rfmt($st['expectancy_r']) ?></td>
      <td class="num"><?= sprintf('%+.2f', $st['t_stat']) ?></td>
      <td class="num <?= $p['end'] >= $p['start'] ? 'pos' : 'neg' ?>"><?= money($p['end']) ?></td>
      <td class="num"><?= sprintf('%+.1f%%', $p['cagr_pct']) ?></td>
      <td class="num"><?= number_format($p['max_dd_pct'], 1) ?>%</td>
      <td class="num"><?= $p['green_months'] ?>/<?= $p['months'] ?></td>
      <td class="<?= $vc ?>"><?= $v ?></td>
    </tr>
    <?php endforeach; ?>
  </table>

  <?php
    $curve = $data['replays']['all']['curve'];
    if (count($curve) > 1):
        $w = 900; $hgt = 220; $pad = 8;
        $xs = array_column($curve, 0); $ys = array_column($curve, 1);
        $x0 = min($xs); $x1 = max($xs); $min = min($ys); $max = max($ys); $span = max($max - $min, 1e-9);
        $path = '';
        foreach ($curve as [$x, $y]) {
            $px = $pad + ($w - 2 * $pad) * ($x - $x0) / max($x1 - $x0, 1);
            $py = $pad + ($hgt - 2 * $pad) * (1 - ($y - $min) / $span);
            $path .= ($path === '' ? 'M' : 'L') . round($px, 1) . ' ' . round($py, 1);
        }
        $start = (float) $data['replays']['all']['start'];
        $baseY = $pad + ($hgt - 2 * $pad) * (1 - ($start - $min) / $span);
  ?>
  <h3>Demo equity — all strategies</h3>
  <svg viewBox="0 0 <?= $w ?> <?= $hgt ?>" class="equity" preserveAspectRatio="none" role="img" aria-label="Walk-forward equity curve">
    <line x1="0" x2="<?= $w ?>" y1="<?= round($baseY, 1) ?>" y2="<?= round($baseY, 1) ?>" class="base"/>
    <path d="<?= $path ?>" class="line <?= end($ys) >= $start ? 'up' : 'down' ?>"/>
  </svg>
  <div class="axis"><span><?= gmdate('Y-m', (int) $x0) ?> · low <?= money($min) ?></span><span>high <?= money($max) ?> · <?= gmdate('Y-m', (int) $x1) ?></span></div>
  <?php endif; ?>

  <h3>By strategy and market</h3>
  <table>
    <tr><th>Strategy</th><th>Market</th><th class="num">Windows traded</th><th class="num">Trades</th><th class="num">Win</th><th class="num">Needed to profit</th><th class="num">Expectancy</th><th class="num">PF</th><th class="num">t-stat</th><th>Verdict</th></tr>
    <?php
      $rows = $data['rows'];
      usort($rows, fn ($a, $b) => [$b["stats"]["trades"] > 0, $b["stats"]["expectancy_r"]] <=> [$a["stats"]["trades"] > 0, $a["stats"]["expectancy_r"]]);
      foreach ($rows as $r): $st = $r['stats']; [$v, $vc] = $verdict($st); ?>
    <tr class="<?= $st['trades'] ? '' : 'dim' ?>">
      <td><?= h($r['class']) ?></td><td><?= h($r['symbol']) ?> <span class="muted"><?= h($r['tf']) ?></span></td>
      <td class="num"><?= $r['active_folds'] ?>/<?= $r['folds'] ?></td><td class="num"><?= $st['trades'] ?></td>
      <td class="num"><?= $st['trades'] ? number_format($st['win_rate'], 0) . '%' : '–' ?></td>
      <td class="num muted"><?= $st['trades'] && isset($st['breakeven_wr']) ? number_format($st['breakeven_wr'], 0) . '%' : '–' ?></td>
      <td class="num <?= $st['expectancy_r'] >= 0 ? 'pos' : 'neg' ?>"><?= $st['trades'] ? rfmt($st['expectancy_r']) : '–' ?></td>
      <td class="num"><?= $st['trades'] ? number_format(min($st['profit_factor'], 99), 2) : '–' ?></td>
      <td class="num"><?= $st['trades'] ? sprintf('%+.2f', $st['t_stat']) : '–' ?></td>
      <td class="<?= $vc ?>"><?= $st['trades'] ? $v : 'never passed the edge gate' ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>
