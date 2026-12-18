<?php
// Backdated report for strategies on paper trial: win rate vs the win rate needed
// to profit (break-even), on all history and walk-forward (unseen data only).
require __DIR__ . '/_cli.php';
TA\Journal::$echo = false;
use TA\{Backtester, CandleStore, Db, Market, Settings, WalkForward};
use TA\Strategy\Registry;
if (in_array('--source=hist', $argv, true)) {
    CandleStore::$seriesTable = 'hist_candles'; // imported long history
}

$line = function (string $label, array $st): void {
    printf("  %-26s trades %4d | win %5.1f%% vs needed %5.1f%% (avg win %.2fx avg loss) => %-9s | %+.3fR/trade  t %+.2f  PF %.2f\n",
        $label, $st['trades'], $st['win_rate'], $st['breakeven_wr'], min($st['payoff'], 99),
        $st['trades'] ? ($st['wr_margin'] > 0 ? 'PROFIT' : 'LOSS') : '-', $st['expectancy_r'], $st['t_stat'], min($st['profit_factor'], 99));
};
foreach (Db::all('SELECT * FROM strategies WHERE pinned=1 ORDER BY id') as $row) {
    $sym = $row['symbol'];
    $tf = $row['timeframe'];
    $params = json_decode($row['params'], true);
    $s = CandleStore::series($sym, $tf);
    printf("\n== %s  %s %s  (%s -> %s, %d candles)\n", Registry::CLASSES[$row['class']]::name(), $sym, $tf, gmdate('Y-m-d', $s['ts'][0]), gmdate('Y-m-d', end($s['ts'])), count($s['c']));
    $base = Settings::get('spread_pips');
    $byYear = [];
    foreach (['with costs' => $base, 'no costs' => '0'] as $k => $sp) {
        Settings::override('spread_pips', $sp);
        $t = Backtester::run(Registry::make($row['class'], $params, $sym), $s, Market::spread($sym));
        $line("all history, $k", WalkForward::stats(array_column($t, 'r')));
        if ($k === 'with costs') {
            foreach ($t as $x) {
                $byYear[gmdate('Y', $x['entry_ts'])][] = $x['r'];
            }
        }
    }
    Settings::override('spread_pips', $base);
    foreach ($byYear as $y => $rs) {
        $line("   $y", WalkForward::stats($rs));
    }
    $wf = WalkForward::run($row['class'], $sym, $tf);
    $line('WALK-FORWARD (unseen)', $wf['stats']);
}
