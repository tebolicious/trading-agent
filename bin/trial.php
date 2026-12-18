<?php
// Put a strategy on a pinned paper-trading trial (forward test).
// Parameters are chosen the way the walk-forward test chooses them: best
// in-sample result on the most recent train window. The nightly optimizer leaves
// pinned strategies alone; the live auto-retire rule still applies.
// Fixed parameters instead (for low-frequency strategies the recent window has too few trades to select from, and
// choosing after seeing results would weaken the trial):
//        php bin/trial.php TrendLondonBreakout USDJPY 1h --params='{"htf_ema":50}'
// Usage: php bin/trial.php LondonBreakout USDJPY 1h        (start / restart)
//        php bin/trial.php --stop LondonBreakout USDJPY 1h (end trial)
require __DIR__ . '/_cli.php';
use TA\{Backtester, CandleStore, Db, Journal, Market, Settings, Stats, WalkForward};
use TA\Strategy\Registry;

$args = array_slice($argv, 1);
$fixed = null;
foreach ($args as $k => $a) {
    if (str_starts_with($a, '--params=')) {
        $fixed = json_decode(substr($a, 9), true);
        if (!is_array($fixed)) { exit("--params must be a JSON object, e.g. --params='{\"htf_ema\":50}'\n"); }
        unset($args[$k]);
    }
}
$args = array_values($args);
$stop = $args && $args[0] === '--stop' ? (bool) array_shift($args) : false;
[$key, $sym, $tf] = $args + [null, null, null];
if (!$key || !$sym || !$tf || !isset(Registry::CLASSES[$key])) {
    exit("Usage: php bin/trial.php [--stop] CLASS SYMBOL TF\n");
}
$sym = strtoupper($sym);
$name = Registry::CLASSES[$key]::name();

if ($stop) {
    Db::exec("UPDATE strategies SET pinned=0, status='retired', notes='forward trial ended manually' WHERE class=? AND symbol=? AND timeframe=?", [$key, $sym, $tf]);
    Journal::log('learn', "$name $tf forward trial STOPPED", [], null, $sym, 'warn');
    exit;
}

CandleStore::sync($sym, $tf);
$s = CandleStore::series($sym, $tf);
$n = count($s['c']);
[$train] = WalkForward::WINDOWS[$tf];
$from = max(0, $n - $train);
$spread = Market::spread($sym);
$best = null;
if ($fixed !== null) {
    // fixed, pre-registered parameters: no selection, no walk-forward requirement
    $st = Registry::make($key, $fixed, $sym);
    $best = ['params' => $st->p, 'is' => Stats::fromR(array_column(Backtester::run($st, $s, $spread), 'r'))];
    $from = 0;
}
// same minimum sample as the walk-forward test (daily bars give fewer trades)
$minTrades = $tf === '1d' ? (int) max(10, Settings::int('opt_min_is_trades') / 2) : Settings::int('opt_min_is_trades');
foreach ($fixed !== null ? [] : Registry::combos($key) as $combo) {
    if (isset($combo['rr']) && $combo['rr'] < Settings::float('min_rr')) {
        continue;
    }
    $st = Registry::make($key, $combo, $sym);
    $is = Stats::fromR(array_column(Backtester::run($st, $s, $spread, $from), 'r'));
    if ($is['trades'] < $minTrades) {
        continue;
    }
    if ($best === null || Stats::score($is) > Stats::score($best['is'])) {
        $best = ['params' => $st->p, 'is' => $is];
    }
}
if ($best === null) {
    exit("No parameter set had enough trades in the recent window.\n");
}
$wf = $fixed !== null ? null : (WalkForward::run($key, $sym, $tf)['stats'] ?? null);
if ($wf === null) {
    $wf = ['expectancy_r' => $best['is']['expectancy_r'], 'win_rate' => $best['is']['win_rate'], 'trades' => $best['is']['trades'], 't_stat' => 0.0];
    $notes = sprintf('FORWARD TRIAL since %s, fixed params. Backtest on the %d stored bars: %+.2fR over %d trades, win %.0f%% (needs %.0f%%)',
        gmdate('Y-m-d'), $n, $best['is']['expectancy_r'], $best['is']['trades'], $best['is']['win_rate'], $best['is']['breakeven_wr']);
} else {
    $notes = sprintf('FORWARD TRIAL since %s. Recent %d bars: %+.2fR over %d trades. Walk-forward: %+.2fR t %+.1f (%d trades)',
        gmdate('Y-m-d'), $n - $from, $best['is']['expectancy_r'], $best['is']['trades'], $wf['expectancy_r'], $wf['t_stat'], $wf['trades']);
}
$existing = Db::one('SELECT id FROM strategies WHERE class=? AND symbol=? AND timeframe=?', [$key, $sym, $tf]);
$row = ['params' => json_encode($best['params']), 'status' => 'active', 'enabled' => 1, 'pinned' => 1,
    'oos_expectancy' => round($wf['expectancy_r'], 3), 'oos_win_rate' => round($wf['win_rate'], 2), 'oos_trades' => $wf['trades'],
    'notes' => mb_substr($notes, 0, 255), 'last_bar_ts' => null];
if ($existing) {
    Db::exec('UPDATE strategies SET ' . implode(', ', array_map(fn ($k) => "$k=?", array_keys($row))) . ' WHERE id=?', [...array_values($row), $existing['id']]);
    $id = (int) $existing['id'];
} else {
    $id = Db::insert('strategies', $row + ['class' => $key, 'symbol' => $sym, 'timeframe' => $tf]);
}
Journal::log('learn', "$name $tf put on PAPER FORWARD TRIAL (pinned)", ['params' => $best['params'], 'recent' => $best['is'], 'walkforward' => $wf], $id, $sym);
echo "$notes\nparams: " . json_encode($best['params']) . "\n";
