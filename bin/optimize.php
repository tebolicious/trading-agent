<?php
// Search for strategies with an edge and (re)activate / retire them. Cron: nightly.
require __DIR__ . '/_cli.php';
$lock = ta_lock('optimize');
TA\Journal::$echo = false;
$t0 = microtime(true);
TA\Journal::log('learn', 'Nightly optimization started');
foreach (TA\Settings::list('watchlist') as $sym) {
    foreach (TA\Settings::timeframes() as $tf) {
        try { TA\CandleStore::sync($sym, $tf); } catch (Throwable $e) { echo "sync $sym $tf failed: {$e->getMessage()}\n"; }
    }
}
$summary = TA\Optimizer::runAll(function (array $r) {
    printf("%-20s %-7s %-4s %s\n", $r['class'], $r['symbol'], $r['tf'], $r['result']);
});
$active = (int) TA\Db::value("SELECT COUNT(*) FROM strategies WHERE status='active'");
$msg = sprintf('Optimization finished in %.0fs: %d active strategies', microtime(true) - $t0, $active);
TA\Journal::log('learn', $msg);
echo $msg . "\n";
