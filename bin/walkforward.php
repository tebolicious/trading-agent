<?php
// Walk-forward "demo replay": does the agent have a strategy with a real edge?
// Usage: php bin/walkforward.php [timeframes=1h,1d,15m]
require __DIR__ . '/_cli.php';
$lock = ta_lock('walkforward');
TA\Journal::$echo = false;
$args = array_slice($argv, 1);
$diagnostic = false;
$symbols = TA\Settings::list('watchlist');
$classes = array_keys(TA\Strategy\Registry::CLASSES);
foreach ($args as $k => $a) {
    if (preg_match('/^--symbols=(.+)$/', $a, $m)) { $symbols = array_map('strtoupper', explode(',', $m[1])); unset($args[$k]); continue; }
    if (preg_match('/^--classes=(.+)$/', $a, $m)) { $classes = explode(',', $m[1]); unset($args[$k]); continue; }
    if ($a === '--source=exness') { // candles imported by bin/import_exness.php
        TA\CandleStore::$seriesTable = 'exness_candles';
        unset($args[$k]);
        continue;
    }
    if ($a === '--source=hist') { // imported long history (bin/import_m1.php)
        TA\CandleStore::$seriesTable = 'hist_candles';
        unset($args[$k]);
        continue;
    }
    if (preg_match('/^--spread=([\d.]+)$/', $a, $m)) { // e.g. --spread=0 : what if trading were free?
        TA\Settings::override('spread_pips', $m[1]);
        $diagnostic = true;
        unset($args[$k]);
    }
}
$tfs = explode(',', array_values($args)[0] ?? '1h,1d,15m');
$start = TA\Settings::float('starting_balance');
$t0 = microtime(true);

$rows = [];
$all = [];
foreach ($symbols as $sym) {
    foreach ($tfs as $tf) {
        foreach ($classes as $key) {
            if (!TA\Strategy\Registry::supports($key, $tf)) { continue; }
            $r = TA\WalkForward::run($key, $sym, $tf);
            if (!$r) { continue; }
            $st = $r['stats'];
            printf("%-19s %-6s %-3s folds %2d/%-2d trades %4d  win %4.0f%% (needs %4.1f%%, payoff %4.2f)  exp %+.3fR  PF %5.2f  t %+.2f\n",
                $key, $sym, $tf, $r['active_folds'], $r['folds'], $st['trades'], $st['win_rate'], $st['breakeven_wr'], min($st['payoff'], 99), $st['expectancy_r'], min($st['profit_factor'], 99), $st['t_stat']);
            $all = array_merge($all, $r['trades']);
            unset($r['trades']);
            $rows[] = $r;
        }
    }
}

// Demo account replays (risk rules applied): everything the agent would have traded, and per timeframe
$replays = ['all' => TA\WalkForward::replay($all, $start)];
foreach ($tfs as $tf) {
    $sub = array_values(array_filter($all, fn ($t) => $t['tf'] === $tf));
    if ($sub) { $replays[$tf] = TA\WalkForward::replay($sub, $start); }
}
echo "\nDEMO ACCOUNT REPLAY (\$" . number_format($start) . " start, " . TA\Settings::get('risk_per_trade_pct') . "% risk, all risk rules)\n";
foreach ($replays as $name => $p) {
    $st = $p['stats'];
    printf("%-4s %5.1f yrs  trades %4d  win %4.0f%%  exp %+.3fR (t %+.2f)  \$%s -> \$%s  (%+.1f%%, %+.1f%%/yr)  maxDD %.1f%%  green months %d/%d\n",
        $name, $p['years'], $st['trades'], $st['win_rate'], $st['expectancy_r'], $st['t_stat'],
        number_format($p['start']), number_format($p['end'], 2), $p['return_pct'], $p['cagr_pct'], $p['max_dd_pct'], $p['green_months'], $p['months']);
}
// thin the equity curves for storage
foreach ($replays as &$p) {
    $step = max(1, (int) ceil(count($p['curve']) / 400));
    $p['curve'] = array_values(array_filter($p['curve'], fn ($k) => $k % $step === 0 || $k === count($p['curve']) - 1, ARRAY_FILTER_USE_KEY));
}
unset($p);
if ($diagnostic) { printf("\n(diagnostic run with spread %s pips - not saved)\n", TA\Settings::get('spread_pips')); exit; }
TA\Db::insert('reports', ['kind' => 'walkforward', 'content' => json_encode(['symbols' => $symbols, 'classes' => $classes, 'rows' => $rows, 'replays' => $replays, 'settings' => TA\Settings::all(), 'source' => TA\CandleStore::$seriesTable])]);
$all = $replays['all'];
TA\Journal::log('learn', sprintf('Walk-forward demo replay: %d OOS trades, expectancy %+.3fR (t %+.2f), $%s -> $%s, max DD %.1f%%',
    $all['stats']['trades'], $all['stats']['expectancy_r'], $all['stats']['t_stat'], number_format($start), number_format($all['end'], 2), $all['max_dd_pct']));
printf("\nDone in %.0fs\n", microtime(true) - $t0);
