<?php
// What happens to an account at different risk levels? Monte Carlo using a
// strategy's real walk-forward trades (unseen data), resampled 10,000 times.
// Usage: php bin/risksim.php [CLASS] [SYMBOL] [TF] [start_balance] [months]
require __DIR__ . '/_cli.php';
TA\Journal::$echo = false;
[$_, $key, $sym, $tf, $start, $months] = $argv + [null, 'LondonBreakout', 'USDJPY', '1h', '2000', '12'];
$start = (float) $start;
$wf = TA\WalkForward::run($key, strtoupper($sym), $tf);
$rs = array_column($wf['trades'], 'r');
if (count($rs) < 30) {
    exit("Not enough walk-forward trades for $key $sym $tf\n");
}
$st = $wf['stats'];
$perMonth = $st['trades'] / max(1, ($wf['to'] - $wf['from']) / (30.4 * 86400));
$n = (int) round($perMonth * $months);
printf("%s %s %s: %d unseen trades, win %.0f%% (needs %.0f%%), %+.3fR/trade, ~%.1f trades/month -> %d trades in %d months\n\n",
    $key, $sym, $tf, count($rs), $st['win_rate'], $st['breakeven_wr'], $st['expectancy_r'], $perMonth, $n, $months);
printf("%-6s %-10s %-18s %-18s %-12s %s\n", 'Risk', 'Per trade', 'Typical end', 'Bad year (1/10)', 'Lose >50%', 'Wiped out (<10%)');
mt_srand(42);
foreach ([0.5, 1, 2, 5, 10, 30] as $f) {
    $ends = [];
    $half = $ruin = 0;
    for ($k = 0; $k < 10000; $k++) {
        $b = $start;
        $min = $start;
        for ($t = 0; $t < $n; $t++) {
            $b = max(0.0, $b * (1 + $f / 100 * $rs[mt_rand(0, count($rs) - 1)]));
            $min = min($min, $b);
        }
        $ends[] = $b;
        $half += $min < $start / 2;
        $ruin += $min < $start / 10;
    }
    sort($ends);
    printf("%-6s %-10s %-18s %-18s %-12s %s\n", "$f%", number_format($start * $f / 100), number_format($ends[5000]), number_format($ends[1000]), sprintf('%.1f%%', $half / 100), sprintf('%.1f%%', $ruin / 100));
}
