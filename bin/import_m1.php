<?php
// Import 1-minute history files into hist_candles (5m, 15m, 1h, 1d), for research only.
//
// Usage: php bin/import_m1.php SYMBOL FILE [FILE...] [--format=histdata|mt5] [--tz=est|mt5|utc|+2]
//   histdata: HistData.com "Generic ASCII" M1 (.zip or .csv): 20240102 170000;O;H;L;C;V
//             timestamps UTC-5 in winter, UTC-4 during European summer time -> default --tz=histdata
//   mt5:      MetaTrader 5 export (History Center / Ctrl+U -> Export bars):
//             2024.01.02<TAB>00:00:00<TAB>O H L C ... in broker server time, usually
//             New York time + 7h (GMT+2 winter, GMT+3 summer)          -> default --tz=mt5
require __DIR__ . '/_cli.php';
TA\Journal::$echo = false;
ini_set('memory_limit', '2048M'); // years of minutes aggregate in memory

$args = array_slice($argv, 1);
$format = null;
$tz = null;
foreach ($args as $k => $a) {
    if (preg_match('/^--format=(\w+)$/', $a, $m)) { $format = $m[1]; unset($args[$k]); }
    elseif (preg_match('/^--tz=(\S+)$/', $a, $m)) { $tz = $m[1]; unset($args[$k]); }
}
$args = array_values($args);
if (count($args) < 2) {
    exit("Usage: php bin/import_m1.php SYMBOL FILE [FILE...] [--format=histdata|mt5] [--tz=est|mt5|utc|+2]\n");
}
$symbol = strtoupper(array_shift($args));
$ny = new DateTimeZone('America/New_York');

/** Seconds to ADD to a file's local timestamp to get UTC. */
$toUtc = function (int $localTs, string $tz) use ($ny): int {
    if ($tz === 'utc') { return 0; }
    if ($tz === 'est') { return 5 * 3600; }
    if ($tz === 'histdata') {
        // Checked against US jobs-report spikes (12:30 UTC in summer): HistData files are
        // UTC-5 in winter but UTC-4 while Europe is on summer time, despite the docs.
        $london = new DateTimeZone('Europe/London');
        return $london->getOffset(new DateTimeImmutable('@' . ($localTs + 5 * 3600))) > 0 ? 4 * 3600 : 5 * 3600;
    }
    if ($tz === 'mt5') { // server time = New York + 7h, so UTC = server - 7h - NY offset
        $nyOff = $ny->getOffset(new DateTimeImmutable('@' . ($localTs - 7 * 3600)));
        return -7 * 3600 - $nyOff;
    }
    if (preg_match('/^[+-]?\d+(\.\d+)?$/', $tz)) { return (int) round(-(float) $tz * 3600); }
    throw new InvalidArgumentException("Unknown --tz $tz");
};

$lines = function (string $file): Generator {
    if (preg_match('/\.zip$/i', $file)) {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) { throw new RuntimeException("Cannot open $file"); }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!preg_match('/\.(csv|txt)$/i', $name)) { continue; }
            $fh = $zip->getStream($name);
            while (($l = fgets($fh)) !== false) { yield $l; }
            fclose($fh);
        }
        $zip->close();
        return;
    }
    $fh = fopen($file, 'r');
    if (!$fh) { throw new RuntimeException("Cannot open $file"); }
    while (($l = fgets($fh)) !== false) { yield $l; }
    fclose($fh);
};

$tfs = ['5m' => 300, '15m' => 900, '1h' => 3600, '1d' => 86400];
$bars = array_fill_keys(array_keys($tfs), []);   // tf => [bucketTs => [o,h,l,c,v,minutes]]
$n = 0;
$skipped = 0;
$minTs = PHP_INT_MAX;
$maxTs = 0;
foreach ($args as $file) {
    foreach ($lines($file) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '<') { continue; } // MT5 header
        $fmt = $format;
        if ($fmt === null) { $fmt = preg_match('/^\d{8} \d{6};/', $line) ? 'histdata' : 'mt5'; }
        if ($fmt === 'histdata') {
            $p = explode(';', $line);
            if (count($p) < 5 || !preg_match('/^(\d{4})(\d{2})(\d{2}) (\d{2})(\d{2})(\d{2})$/', $p[0], $d)) { $skipped++; continue; }
            $local = gmmktime((int) $d[4], (int) $d[5], 0, (int) $d[2], (int) $d[3], (int) $d[1]);
            [$o, $h, $l, $c] = array_map('floatval', array_slice($p, 1, 4));
            $v = (float) ($p[5] ?? 0);
            $zone = $tz ?? 'histdata';
        } else {
            $p = preg_split('/[\t,; ]+/', $line);
            if (count($p) < 6 || !preg_match('/^(\d{4})[.\-](\d{2})[.\-](\d{2})$/', $p[0], $d) || !preg_match('/^(\d{2}):(\d{2})/', $p[1], $t)) { $skipped++; continue; }
            $local = gmmktime((int) $t[1], (int) $t[2], 0, (int) $d[2], (int) $d[3], (int) $d[1]);
            [$o, $h, $l, $c] = array_map('floatval', array_slice($p, 2, 4));
            $v = (float) ($p[6] ?? 0);
            $zone = $tz ?? 'mt5';
        }
        if ($h < $l || $o <= 0) { $skipped++; continue; }
        $ts = $local + $toUtc($local, $zone);
        $minTs = min($minTs, $ts);
        $maxTs = max($maxTs, $ts);
        $n++;
        foreach ($tfs as $tf => $sec) {
            $b = intdiv($ts, $sec) * $sec;
            if (!isset($bars[$tf][$b])) {
                $bars[$tf][$b] = [$o, $h, $l, $c, $v, 1];
            } else {
                $x = &$bars[$tf][$b];
                $x[1] = max($x[1], $h);
                $x[2] = min($x[2], $l);
                $x[3] = $c;
                $x[4] += $v;
                $x[5]++;
                unset($x);
            }
        }
    }
}
if ($n === 0) {
    exit("No 1-minute rows read ($skipped lines skipped). Check --format.\n");
}

$pdo = TA\Db::pdo();
foreach ($bars as $tf => $list) {
    ksort($list);
    $rows = 0;
    $batch = [];
    $flush = function () use (&$batch, $pdo) {
        if (!$batch) { return; }
        $sql = 'INSERT INTO hist_candles (symbol, timeframe, ts, open, high, low, close, volume) VALUES '
            . implode(',', array_fill(0, count($batch), '(?,?,?,?,?,?,?,?)'))
            . ' ON DUPLICATE KEY UPDATE open=VALUES(open), high=VALUES(high), low=VALUES(low), close=VALUES(close), volume=VALUES(volume)';
        $pdo->prepare($sql)->execute(array_merge(...$batch));
        $batch = [];
    };
    foreach ($list as $ts => [$o, $h, $l, $c, $v, $mins]) {
        if ($tf === '1d' && $mins < 240) { continue; } // Sunday-evening stubs / holidays
        $batch[] = [$symbol, $tf, $ts, $o, $h, $l, $c, $v];
        $rows++;
        if (count($batch) >= 1000) { $flush(); }
    }
    $flush();
    printf("%s %-3s: %7d candles\n", $symbol, $tf, $rows);
}
printf("Imported %d one-minute rows (%s -> %s UTC), %d lines skipped\n", $n, gmdate('Y-m-d H:i', $minTs), gmdate('Y-m-d H:i', $maxTs), $skipped);
