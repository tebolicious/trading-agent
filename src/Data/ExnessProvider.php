<?php
declare(strict_types=1);

namespace TA\Data;

use TA\Broker\ExnessBroker;

/**
 * Mid-price candles (average of bid and ask) from the Exness Trader API: the same feed the
 * orders are filled on. Limits: 1000 candles per request, 2 requests/second (ExnessClient
 * spaces candle calls out), M5/M15 about 2 years of history, H1/D1 5+ years.
 */
final class ExnessProvider implements Provider
{
    // our timeframe => [Exness timeframe, bar seconds, request span (< 1000 bars), default history days]
    private const TF = [
        '5m'  => ['M5',  300,   3 * 86400,   60],
        '15m' => ['M15', 900,   10 * 86400,  60],
        '1h'  => ['H1',  3600,  40 * 86400,  730],
        '1d'  => ['D1',  86400, 900 * 86400, 3650],
    ];
    private static ?ExnessBroker $broker = null;

    public function candles(string $symbol, string $tf, ?int $since): array
    {
        if (!isset(self::TF[$tf])) {
            throw new \RuntimeException("Exness provider: unsupported timeframe $tf");
        }
        [$ex, $bar, $span, $defDays] = self::TF[$tf];
        self::$broker ??= new ExnessBroker();
        $instrument = self::$broker->name($symbol);
        $api = self::$broker->client();
        $path = '/v1/market-data/accounts/' . rawurlencode($api->accountId) . '/candles';
        $ap = $api->accessPoint();
        $now = time();
        $from = $since ?? $now - $defDays * 86400;
        $iso = fn (int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);

        $out = [];
        for ($t = $from; $t < $now; $t += $span) {
            $q = ['instrument' => $instrument, 'timeframe' => $ex, 'from' => $iso($t), 'to' => $iso(min($t + $span, $now)), 'price_type' => 'both'];
            $status = 0;
            $d = [];
            for ($try = 0; $try < 3; $try++) {
                [$status, $d] = $api->raw('GET', $ap, $path, $q);
                if ($status !== 429) {
                    break;
                }
                sleep(2);
            }
            if ($status !== 200) {
                throw new \RuntimeException("Exness candles $symbol $tf HTTP $status: " . substr(json_encode($d), 0, 200));
            }
            foreach ($d['candles'] ?? [] as $c) {
                $ts = strtotime((string) $c['time']);
                if ($ts === false || $ts + $bar > $now || !isset($c['bid']['open'], $c['ask']['open'])) {
                    continue; // still-forming bar, or no two-sided quote
                }
                $out[$ts] = [
                    $ts,
                    ($c['bid']['open'] + $c['ask']['open']) / 2,
                    ($c['bid']['high'] + $c['ask']['high']) / 2,
                    ($c['bid']['low'] + $c['ask']['low']) / 2,
                    ($c['bid']['close'] + $c['ask']['close']) / 2,
                    (int) ($c['volume'] ?? 0),
                ];
            }
        }
        ksort($out);
        return array_values($out);
    }
}
