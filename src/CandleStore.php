<?php
declare(strict_types=1);

namespace TA;

use TA\Data\ExnessClient;
use TA\Data\ExnessProvider;
use TA\Data\FallbackProvider;
use TA\Data\OandaProvider;
use TA\Data\Provider;
use TA\Data\YahooProvider;

final class CandleStore
{
    /** Table series() reads: 'candles' (live feed) or 'hist_candles' (imported long history). */
    public static string $seriesTable = 'candles';

    public static function provider(): Provider
    {
        $p = Config::get('data_provider');
        if ($p === 'oanda') {
            return new OandaProvider();
        }
        if ($p === 'exness' && ExnessClient::configured()) {
            return new FallbackProvider(new ExnessProvider(), new YahooProvider()); // Exness first, Yahoo as backup
        }
        return new YahooProvider();
    }

    /**
     * Download new closed candles into MySQL. Returns number of rows written.
     * $backfillDays re-downloads (and overwrites) that many days of recent bars, e.g. after a source change.
     */
    public static function sync(string $symbol, string $tf, ?int $backfillDays = null): int
    {
        $last = Db::value('SELECT MAX(ts) FROM candles WHERE symbol = ? AND timeframe = ?', [$symbol, $tf]);
        $since = $last === null ? null : (int) $last;
        if ($backfillDays !== null) {
            $since = time() - $backfillDays * 86400;
        }
        $rows = self::provider()->candles($symbol, $tf, $since);
        if (!$rows) {
            return 0;
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        $st = $pdo->prepare(
            'INSERT INTO candles (symbol, timeframe, ts, open, high, low, close, volume) VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE open=VALUES(open), high=VALUES(high), low=VALUES(low), close=VALUES(close), volume=VALUES(volume)'
        );
        foreach ($rows as [$ts, $o, $h, $l, $c, $v]) {
            $st->execute([$symbol, $tf, $ts, $o, $h, $l, $c, $v]);
        }
        $pdo->commit();
        return count($rows);
    }

    /**
     * Load candles as column arrays: ['ts'=>[], 'o'=>[], 'h'=>[], 'l'=>[], 'c'=>[]].
     * $limit = 0 loads everything.
     */
    public static function series(string $symbol, string $tf, int $limit = 0, ?int $sinceTs = null): array
    {
        $sql = 'SELECT ts, open, high, low, close, volume FROM ' . self::$seriesTable . ' WHERE symbol = ? AND timeframe = ?';
        $args = [$symbol, $tf];
        if ($sinceTs !== null) {
            $sql .= ' AND ts >= ?';
            $args[] = $sinceTs;
        }
        if ($limit > 0) {
            $sql = "SELECT * FROM ($sql ORDER BY ts DESC LIMIT " . (int) $limit . ') x';
        }
        $rows = Db::all($sql . ' ORDER BY ts ASC', $args);
        $s = ['ts' => [], 'o' => [], 'h' => [], 'l' => [], 'c' => [], 'v' => []];
        foreach ($rows as $r) {
            $s['ts'][] = (int) $r['ts'];
            $s['o'][] = (float) $r['open'];
            $s['h'][] = (float) $r['high'];
            $s['l'][] = (float) $r['low'];
            $s['c'][] = (float) $r['close'];
            $s['v'][] = (float) ($r['volume'] ?? 0);   // tick volume (0 on older Yahoo FX candles)
        }
        return $s;
    }

    /** Most recent close from the finest timeframe stored. */
    public static function lastClose(string $symbol): ?float
    {
        $row = Db::one(
            "SELECT close FROM candles WHERE symbol = ? ORDER BY FIELD(timeframe,'5m','15m','1h','1d'), ts DESC LIMIT 1",
            [$symbol]
        );
        return $row ? (float) $row['close'] : null;
    }

    public static function lastTs(string $symbol, string $tf): ?int
    {
        $v = Db::value('SELECT MAX(ts) FROM candles WHERE symbol = ? AND timeframe = ?', [$symbol, $tf]);
        return $v === null ? null : (int) $v;
    }
}
