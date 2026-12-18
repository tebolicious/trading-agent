<?php
// Download candle history for the watchlist. Usage: php bin/sync.php [SYMBOL] [TF]
require __DIR__ . '/_cli.php';
$symbols = isset($argv[1]) ? [strtoupper($argv[1])] : TA\Settings::list('watchlist');
$tfs = isset($argv[2]) ? [$argv[2]] : TA\Settings::timeframes();
foreach ($symbols as $sym) {
    foreach ($tfs as $tf) {
        try {
            $n = TA\CandleStore::sync($sym, $tf);
            $total = TA\Db::value('SELECT COUNT(*) FROM candles WHERE symbol=? AND timeframe=?', [$sym, $tf]);
            echo "$sym $tf: +$n rows (total $total)\n";
        } catch (Throwable $e) {
            echo "$sym $tf: ERROR " . $e->getMessage() . "\n";
        }
    }
}
