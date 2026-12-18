<?php
// Real broker spreads recorded by the MT5 bridge, and what they mean for the
// strategies on trial: re-runs each one on long history at the measured cost.
// Usage: php bin/spreads.php [days=7]
require __DIR__ . '/_cli.php';
TA\Journal::$echo = false;
use TA\{Backtester, CandleStore, Db, Market, Settings, WalkForward};
use TA\Broker\Mt5Bridge;
use TA\Strategy\Registry;

$sp = Mt5Bridge::spreads((int) ($argv[1] ?? 7));
if (!$sp) {
    exit("No spreads recorded yet: the MT5 bridge EA has not reported.\n");
}
echo "Broker spreads (pips; gold in \$0.10 steps) - backtests assume " . Settings::get('spread_pips') . "\n";
foreach ($sp as $sym => $s) {
    printf("  %-7s avg %5.2f  median %5.2f  (%d samples)\n", $sym, $s['avg'], $s['median'], $s['samples']);
}
echo "\nTrial strategies re-tested at the real spread (all history; commission not included):\n";
foreach (Db::all('SELECT * FROM strategies WHERE pinned=1') as $row) {
    $sym = $row['symbol'];
    if (!isset($sp[$sym])) {
        continue;
    }
    CandleStore::$seriesTable = Db::value('SELECT COUNT(*) FROM hist_candles WHERE symbol=? AND timeframe=?', [$sym, $row['timeframe']]) ? 'hist_candles' : 'candles';
    $s = CandleStore::series($sym, $row['timeframe']);
    // Market::spread scales gold from the FX pip setting, so convert back
    $pips = Market::isGold($sym) ? $sp[$sym]['avg'] * Market::pip($sym) / (3 * Market::pip($sym) / 1.5) : $sp[$sym]['avg'];
    Settings::override('spread_pips', (string) $pips);
    $t = Backtester::run(Registry::make($row['class'], json_decode($row['params'], true), $sym), $s, Market::spread($sym));
    $st = WalkForward::stats(array_column($t, 'r'));
    printf("  %s %s %s at %.2f pips: %d trades, win %.1f%% vs needed %.1f%%, %+.3fR/trade, t %+.2f (%s)\n",
        $row['class'], $sym, $row['timeframe'], $sp[$sym]['avg'], $st['trades'], $st['win_rate'], $st['breakeven_wr'], $st['expectancy_r'], $st['t_stat'], CandleStore::$seriesTable);
}
