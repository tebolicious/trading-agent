<?php
// Test research-based rules exactly as published: FIXED parameters, no tuning,
// over all available history. Because nothing is fitted, the whole history is
// out-of-sample for these rules. Reports net (with costs) and gross (no costs).
// Usage: php bin/hypothesis.php [filter]
require __DIR__ . '/_cli.php';
TA\Journal::$echo = false;
use TA\{Backtester, CandleStore, Market, Settings, WalkForward};
use TA\Strategy\Registry;

$fx = ['EURUSD', 'GBPUSD', 'USDJPY', 'AUDUSD', 'USDCAD', 'USDCHF', 'NZDUSD'];

// Each hypothesis: [label, class, timeframe, [symbol => params]]
$H = [];
// H1 Breedon & Ranaldo: a currency weakens during its own local trading hours,
//    USD weakens during US hours.
$H[] = ['H1a European currencies weaken in European hours (08-13 London)', 'TimeOfDay', '1h', [
    'EURUSD' => ['entry_hour' => 8, 'exit_hour' => 13, 'side' => 'sell'],
    'GBPUSD' => ['entry_hour' => 8, 'exit_hour' => 13, 'side' => 'sell'],
    'USDCHF' => ['entry_hour' => 8, 'exit_hour' => 13, 'side' => 'buy'],
]];
$H[] = ['H1b USD weakens in US hours (13-20 London)', 'TimeOfDay', '1h', [
    'EURUSD' => ['entry_hour' => 13, 'exit_hour' => 20, 'side' => 'buy'],
    'GBPUSD' => ['entry_hour' => 13, 'exit_hour' => 20, 'side' => 'buy'],
    'AUDUSD' => ['entry_hour' => 13, 'exit_hour' => 20, 'side' => 'buy'],
    'NZDUSD' => ['entry_hour' => 13, 'exit_hour' => 20, 'side' => 'buy'],
    'USDJPY' => ['entry_hour' => 13, 'exit_hour' => 20, 'side' => 'sell'],
    'USDCHF' => ['entry_hour' => 13, 'exit_hour' => 20, 'side' => 'sell'],
]];
$H[] = ['H1c Asia-Pacific currencies weaken in Asian hours (00-07 London)', 'TimeOfDay', '1h', [
    'USDJPY' => ['entry_hour' => 0, 'exit_hour' => 7, 'side' => 'buy'],
    'AUDUSD' => ['entry_hour' => 0, 'exit_hour' => 7, 'side' => 'sell'],
    'NZDUSD' => ['entry_hour' => 0, 'exit_hour' => 7, 'side' => 'sell'],
]];
// H2 Gold rises in Asian hours, falls the rest of the day (CBS thesis 2019)
$H[] = ['H2a Gold rises in Asian hours (00-08 London)', 'TimeOfDay', '1h', ['XAUUSD' => ['entry_hour' => 0, 'exit_hour' => 8, 'side' => 'buy']]];
$H[] = ['H2b Gold falls London+NY (08-20 London)', 'TimeOfDay', '1h', ['XAUUSD' => ['entry_hour' => 8, 'exit_hour' => 20, 'side' => 'sell']]];
// H3 Krohn et al.: USD strengthens into the 4pm London fix and reverses after
$usdPairs = array_fill_keys($fx, []);
$H[] = ['H3a Fix reversal, every day (USD up 2h before fix -> short USD 2h)', 'FixReversal', '1h', array_map(fn () => ['hold' => 2, 'pre' => 2, 'cond' => 1, 'month_end' => 0], $usdPairs)];
$H[] = ['H3b Fix reversal, every day, unconditional (short USD 16-18)', 'FixReversal', '1h', array_map(fn () => ['hold' => 2, 'pre' => 2, 'cond' => 0, 'month_end' => 0], $usdPairs)];
$H[] = ['H3c Fix reversal, MONTH-END only (short USD 16-18)', 'FixReversal', '1h', array_map(fn () => ['hold' => 2, 'pre' => 2, 'cond' => 0, 'month_end' => 1], $usdPairs)];
$H[] = ['H3d Fix reversal, MONTH-END, USD up before fix', 'FixReversal', '1h', array_map(fn () => ['hold' => 2, 'pre' => 2, 'cond' => 1, 'month_end' => 1], $usdPairs)];
// H4 ICT Silver Bullet (YouTube), standard rules: 10-11 AM NY, sweep + FVG, 2R
foreach (['5m', '15m'] as $tf) {
    $H[] = ["H4 ICT Silver Bullet $tf (10-11 AM NY, 2R)", 'SilverBullet', $tf, array_fill_keys(['EURUSD', 'GBPUSD', 'XAUUSD'], ['window_on' => 1, 'lookback' => 20, 'window' => 10, 'rr' => 2.0])];
    $H[] = ["H4b same pattern at ANY hour $tf", 'SilverBullet', $tf, array_fill_keys(['EURUSD', 'GBPUSD', 'XAUUSD'], ['window_on' => 0, 'lookback' => 20, 'window' => 10, 'rr' => 2.0])];
}

$filter = $argv[1] ?? '';
$base = Settings::get('spread_pips');
$summary = [];
foreach ($H as [$label, $key, $tf, $markets]) {
    if ($filter !== '' && stripos($label, $filter) === false) {
        continue;
    }
    echo "\n== $label  [$key $tf]\n";
    $poolNet = $poolGross = [];
    $byYear = [];
    foreach ($markets as $sym => $params) {
        $s = CandleStore::series($sym, $tf);
        if (count($s['c']) < 300) {
            echo "  $sym: no data\n";
            continue;
        }
        $res = [];
        foreach (['net' => $base, 'gross' => '0'] as $kind => $sp) {
            Settings::override('spread_pips', $sp);
            $st = Registry::make($key, $params, $sym);
            $res[$kind] = Backtester::run($st, $s, Market::spread($sym));
        }
        Settings::override('spread_pips', $base);
        $net = array_column($res['net'], 'r');
        $gross = array_column($res['gross'], 'r');
        $pips = array_map(fn ($t) => ($t['exit'] - $t['entry']) * ($t['side'] === 'buy' ? 1 : -1) / Market::pip($sym), $res['net']);
        $sn = WalkForward::stats($net);
        $sg = WalkForward::stats($gross);
        printf("  %-7s %s->%s trades %4d  win %3.0f%%  net %+.3fR (t %+.2f)  gross %+.3fR (t %+.2f)  avg %+.1f pips/trade net\n",
            $sym, gmdate('Y-m', $s['ts'][0]), gmdate('Y-m', end($s['ts'])), $sn['trades'], $sn['win_rate'], $sn['expectancy_r'], $sn['t_stat'], $sg['expectancy_r'], $sg['t_stat'], $pips ? array_sum($pips) / count($pips) : 0);
        $poolNet = array_merge($poolNet, $net);
        $poolGross = array_merge($poolGross, $gross);
        foreach ($res['net'] as $t) {
            $byYear[gmdate('Y', $t['entry_ts'])][] = $t['r'];
        }
    }
    if (!$poolNet) {
        continue;
    }
    $pn = WalkForward::stats($poolNet);
    $pg = WalkForward::stats($poolGross);
    ksort($byYear);
    $years = implode('  ', array_map(fn ($y, $rs) => sprintf('%s:%+.2f', $y, array_sum($rs) / count($rs)), array_keys($byYear), $byYear));
    printf("  POOLED  trades %4d  win %3.0f%%  NET %+.3fR (t %+.2f)  GROSS %+.3fR (t %+.2f)\n  by year (net R/trade): %s\n", $pn['trades'], $pn['win_rate'], $pn['expectancy_r'], $pn['t_stat'], $pg['expectancy_r'], $pg['t_stat'], $years);
    $summary[] = [$label, $pn, $pg];
}
echo "\n================ SUMMARY (fixed rules, no tuning) ================\n";
foreach ($summary as [$label, $pn, $pg]) {
    $verdict = $pn['expectancy_r'] > 0 && $pn['t_stat'] >= 2 ? 'EDGE AFTER COSTS' : ($pg['t_stat'] >= 2 ? 'real effect, costs eat it' : ($pn['expectancy_r'] > 0 ? 'positive, not significant' : 'no edge'));
    printf("%-66s n=%4d  net %+.3fR t %+.2f | gross t %+.2f  => %s\n", $label, $pn['trades'], $pn['expectancy_r'], $pn['t_stat'], $pg['t_stat'], $verdict);
}
