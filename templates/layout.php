<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($pages[$page] ?? ($hiddenPages[$page] ?? '')) ?> · Trading Agent</title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="top">
  <div class="brand">EDGE<span>Trading Agent</span></div>
  <nav>
    <?php foreach ($pages as $k => $label): ?>
      <a href="?page=<?= $k ?>" class="<?= $k === $page ? 'on' : '' ?>"><?= h($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="status">
    <span class="pill <?= $mode === 'paper' ? 'paper' : 'live' ?>"><?= match ($mode) {
        'paper' => 'PAPER',
        'exness' => 'EXNESS',
        'mt5' => 'MT5',
        default => 'OANDA ' . strtoupper((string) TA\Config::get('oanda.env')),
    } ?></span>
    <?php $on = TA\Settings::get('trading_enabled') === '1'; ?>
    <form method="post" class="inline">
      <?= csrf() ?><input type="hidden" name="action" value="kill"><input type="hidden" name="back" value="<?= h($page) ?>">
      <input type="hidden" name="value" value="<?= $on ? '0' : '1' ?>">
      <button class="pill <?= $on ? 'on' : 'off' ?>" title="Kill switch"><?= $on ? '● Trading ON' : '■ Trading OFF' ?></button>
    </form>
    <a href="?page=logout" class="muted">Log out</a>
  </div>
</header>
<?php
  $hb = TA\Heartbeat::status();
  $hbText = match ($hb['state']) {
      'running'  => 'Agent running',
      'degraded' => 'Agent running, last cycle FAILED',
      'stale'    => 'AGENT STOPPED - no cycle for ' . TA\Heartbeat::ago($hb['last_cycle_age_s']),
      'disabled' => 'Agent switched OFF on this machine',
      default    => 'Agent has never run',
  };
?>
<div class="hb hb-<?= h($hb['state']) ?>" title="Cron should start a cycle every minute">
  <b>● <?= h($hbText) ?></b>
  <span>last cycle <?= h(TA\Heartbeat::ago($hb['last_cycle_age_s'])) ?><?= $hb['host'] ? ' on ' . h($hb['host']) : '' ?></span>
  <span>open trades <?= (int) $hb['open_trades'] ?></span>
  <span>last trade <?= h(TA\Heartbeat::ago($hb['last_trade_age_s'])) ?></span>
  <?php if ($hb['last_error'] && ($hb['last_error_age_s'] ?? 99999) < 3600): ?><span class="hb-err">error <?= h(TA\Heartbeat::ago($hb['last_error_age_s'])) ?>: <?= h($hb['last_error']) ?></span><?php endif; ?>
</div>
<main>
<?php if ($f = flash()): ?><div class="flash <?= h($f[1]) ?>"><?= h($f[0]) ?></div><?php endif; ?>
<?php if ($brokerError): ?><div class="flash err">Broker: <?= h($brokerError) ?></div><?php endif; ?>
<?= $content ?>
</main>
<footer>Trading involves risk of loss. Past and backtested results do not guarantee future results. Prove it on demo first.</footer>
</body>
</html>
