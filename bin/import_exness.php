<?php
// Import candle history from the Exness API into exness_candles (bid prices), for backtests.
// Kept separate from hist_candles so other imported history is never overwritten.
// Usage: php bin/import_exness.php [SYMBOL,SYMBOL|all] [timeframes=1h,15m,5m,1d] [--days=N]
// Depth seen on a demo account: H1/D1 5+ years, M5/M15 about 2 years (M1 only a short window).
// Limits: 1000 candles per request, 2 requests/second (ExnessClient throttles).
require __DIR__ . '/_cli.php';
TA\Journal::$echo = false;
TA\Db::exec('CREATE TABLE IF NOT EXISTS exness_candles LIKE candles');

$args = array_slice($argv, 1);
$days = null;
foreach ($args as $k => $a) {
    if (preg_match('/^--days=(\d+)$/', $a, $m)) { $days = (int) $m[1]; unset($args[$k]); }
}
$args = array_values($args);
$symbols = ($args[0] ?? 'all') === 'all' ? TA\Settings::list('watchlist') : array_map('strtoupper', explode(',', $args[0]));
$tfs = explode(',', $args[1] ?? '1h,15m,5m,1d');

// our timeframe => [Exness timeframe, seconds per bar, request span in seconds (< 1000 bars), default history days]
$map = [
    '5m'  => ['M5',  300,   3 * 86400,   730],
    '15m' => ['M15', 900,   10 * 86400,  730],
    '1h'  => ['H1',  3600,  40 * 86400,  2190],
    '1d'  => ['D1',  86400, 900 * 86400, 2190],
];

$api = new TA\Data\ExnessClient();
$ap = $api->accessPoint();
$path = '/v1/market-data/accounts/' . rawurlencode($api->accountId) . '/candles';
$iso = fn (int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);
$now = time();

foreach ($symbols as $sym) {
    $name = $sym; // Exness instrument names match ours for the watchlist (EURUSD, XAUUSD ...)
    foreach ($tfs as $tf) {
        if (!isset($map[$tf])) { echo "skip unknown timeframe $tf\n"; continue; }
        [$ex, $bar, $span, $defDays] = $map[$tf];
        $from = $now - ($days ?? $defDays) * 86400;
        $total = 0;
        $errors = 0;
        for ($t = $from; $t < $now; $t += $span) {
            $q = ['instrument' => $name, 'timeframe' => $ex, 'from' => $iso($t), 'to' => $iso(min($t + $span, $now)), 'price_type' => 'bid'];
            for ($try = 0; $try < 5; $try++) {
                [$status, $d] = $api->raw('GET', $ap, $path, $q);
                if ($status !== 429) { break; }
                sleep(2);
            }
            if ($status !== 200) { $errors++; if ($errors > 3) { echo "  $sym $tf: giving up after errors, last: " . json_encode($d) . "\n"; break; } continue; }
            $rows = [];
            foreach ($d['candles'] ?? [] as $c) {
                $ts = strtotime((string) $c['time']);
                $p = $c['bid'] ?? $c; // price_type=bid returns flat OHLC fields
                if ($ts === false || $ts + $bar > $now || !isset($p['open'], $p['high'], $p['low'], $p['close'])) { continue; } // skip the still-forming bar
                $rows[] = [$sym, $tf, $ts, $p['open'], $p['high'], $p['low'], $p['close'], (int) ($c['volume'] ?? 0)];
            }
            if ($rows) {
                $sql = 'INSERT INTO exness_candles (symbol, timeframe, ts, open, high, low, close, volume) VALUES '
                    . implode(',', array_fill(0, count($rows), '(?,?,?,?,?,?,?,?)'))
                    . ' ON DUPLICATE KEY UPDATE open=VALUES(open), high=VALUES(high), low=VALUES(low), close=VALUES(close), volume=VALUES(volume)';
                TA\Db::exec($sql, array_merge(...$rows));
                $total += count($rows);
            }
        }
        $r = TA\Db::all('SELECT MIN(ts) a, MAX(ts) b, COUNT(*) n FROM exness_candles WHERE symbol=? AND timeframe=?', [$sym, $tf])[0];
        printf("%-7s %-3s imported %6d  | table now %6d bars %s .. %s\n", $sym, $tf, $total, $r['n'],
            $r['a'] ? gmdate('Y-m-d', (int) $r['a']) : '-', $r['b'] ? gmdate('Y-m-d H:i', (int) $r['b']) : '-');
    }
}
