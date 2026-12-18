<?php
declare(strict_types=1);

namespace TA\Data;

use TA\Market;

/**
 * Free FX candles from Yahoo Finance's chart endpoint (no API key).
 * Limits: 15m ≈ last 60 days, 1h ≈ last 730 days. Prices are mid quotes and
 * may differ slightly from your broker's. Good for research and paper trading.
 */
final class YahooProvider implements Provider
{
    private const INTERVAL = ['5m' => '5m', '15m' => '15m', '1h' => '60m', '1d' => '1d'];
    private const MAX_RANGE = ['5m' => '60d', '15m' => '60d', '1h' => '730d', '1d' => '10y'];

    public function candles(string $symbol, string $tf, ?int $since): array
    {
        $range = self::MAX_RANGE[$tf];
        if ($since !== null) {
            $age = time() - $since;
            $range = match (true) {
                $age < 4 * 86400 => '5d',
                $age < 28 * 86400 => '1mo',
                default => $range,
            };
        }
        $url = sprintf(
            'https://query1.finance.yahoo.com/v8/finance/chart/%s?interval=%s&range=%s',
            // Yahoo has no spot gold: COMEX gold futures (GC=F) are used as a close proxy
            rawurlencode($symbol === 'XAUUSD' ? 'GC=F' : $symbol . '=X'),
            self::INTERVAL[$tf],
            $range
        );
        [$status, $body] = Http::request('GET', $url);
        if ($status !== 200) {
            throw new \RuntimeException("Yahoo $symbol $tf HTTP $status: " . substr($body, 0, 200));
        }
        $json = json_decode($body, true);
        $r = $json['chart']['result'][0] ?? null;
        if (!$r || empty($r['timestamp'])) {
            throw new \RuntimeException("Yahoo $symbol $tf: empty result");
        }
        $q = $r['indicators']['quote'][0];
        $tfSec = Market::tfSeconds($tf);
        $now = time();
        $out = [];
        foreach ($r['timestamp'] as $k => $ts) {
            $o = $q['open'][$k] ?? null;
            $h = $q['high'][$k] ?? null;
            $l = $q['low'][$k] ?? null;
            $c = $q['close'][$k] ?? null;
            if ($o === null || $h === null || $l === null || $c === null) {
                continue;
            }
            $ts = intdiv((int) $ts, $tfSec) * $tfSec; // align to bar start
            if ($h == $l && $tf !== '1d') {
                continue; // flat placeholder bar (market closed)
            }
            if ($ts + $tfSec > $now) {
                continue; // bar still forming
            }
            if ($since !== null && $ts < $since) {
                continue;
            }
            // de-duplicate (last value wins) while keeping order
            $out[$ts] = [$ts, (float) $o, (float) max($h, $o, $c), (float) min($l, $o, $c), (float) $c, (int) ($q['volume'][$k] ?? 0)];
        }
        ksort($out);
        return array_values($out);
    }
}
