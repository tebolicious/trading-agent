<?php
// Backtest one strategy. Usage: php bin/backtest.php EmaTrendPullback GBPUSD 1h ['{"rr":2}']
require __DIR__ . '/_cli.php';
foreach ($argv as $k => $a) { // --source=exness : candles imported by bin/import_exness.php
    if ($a === '--source=exness') { TA\CandleStore::$seriesTable = 'exness_candles'; unset($argv[$k]); }
    elseif ($a === '--source=hist') { TA\CandleStore::$seriesTable = 'hist_candles'; unset($argv[$k]); }
}
$argv = array_values($argv);
[$_, $key, $sym, $tf] = $argv + [null, 'EmaTrendPullback', 'GBPUSD', '1h'];
$params = isset($argv[4]) ? json_decode($argv[4], true) : [];
$st = TA\Strategy\Registry::make($key, $params ?? [], strtoupper($sym));
$s = TA\CandleStore::series(strtoupper($sym), $tf);
if (!$s['c']) { exit("No candles. Run: php bin/sync.php $sym $tf\n"); }
$trades = TA\Backtester::run($st, $s, TA\Market::spread(strtoupper($sym)));
$stats = TA\Stats::fromR(array_column($trades, 'r'), TA\Settings::float('risk_per_trade_pct'));
printf("%s %s %s  %s -> %s  (%d bars)\nparams %s\n\n", $st::name(), $sym, $tf, gmdate('Y-m-d', $s['ts'][0]), gmdate('Y-m-d', end($s['ts'])), count($s['c']), json_encode($st->p));
printf("  win rate %.1f%% vs break-even %.1f%% (avg win is %.2fx avg loss) -> %s\n\n", $stats['win_rate'], $stats['breakeven_wr'], $stats['payoff'], $stats['wr_margin'] > 0 ? 'PROFITABLE' : 'losing');
foreach ($stats as $k => $v) { printf("  %-18s %s\n", $k, is_float($v) ? round($v, 3) : $v); }
