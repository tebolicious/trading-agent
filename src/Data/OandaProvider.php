<?php
declare(strict_types=1);

namespace TA\Data;

/** Mid-price candles from OANDA (needs a free practice account token). */
final class OandaProvider implements Provider
{
    private const GRAN = ['5m' => 'M5', '15m' => 'M15', '1h' => 'H1', '1d' => 'D'];

    public function candles(string $symbol, string $tf, ?int $since): array
    {
        $q = ['granularity' => self::GRAN[$tf], 'price' => 'M'];
        if ($since === null) {
            $q['count'] = 5000;
        } else {
            $q['from'] = (string) $since;
        }
        $res = OandaClient::call('GET', '/v3/instruments/' . OandaClient::instrument($symbol) . '/candles?' . http_build_query($q));
        $out = [];
        foreach ($res['candles'] ?? [] as $c) {
            if (empty($c['complete'])) {
                continue;
            }
            $m = $c['mid'];
            $out[] = [(int) floor((float) $c['time']), (float) $m['o'], (float) $m['h'], (float) $m['l'], (float) $m['c'], (int) $c['volume']];
        }
        return $out;
    }
}
