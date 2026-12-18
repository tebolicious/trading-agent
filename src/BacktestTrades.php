<?php
declare(strict_types=1);

namespace TA;

use TA\Strategy\Registry;

/**
 * Rebuilds the individual simulated trades behind a stored optimizer result (a row of `backtests`), so they can be
 * inspected and checked against a chart. The strategy code is deterministic, so the same parameters over the same
 * period give the same trades the optimizer counted.
 */
final class BacktestTrades
{
    /** @return array{trades:array,stats:array,matches:bool} */
    public static function generate(array $b): array
    {
        $s = CandleStore::series($b['symbol'], $b['timeframe']);
        $n = count($s['c']);
        $from = 0;
        $to = $n;
        foreach ($s['ts'] as $i => $t) {
            if ($t >= (int) $b['period_from']) {
                $from = $i;
                break;
            }
        }
        foreach ($s['ts'] as $i => $t) {
            if ($t > (int) $b['period_to']) {
                $to = $i;
                break;
            }
        }
        $st = Registry::make($b['class'], json_decode($b['params'], true) ?: [], $b['symbol']);
        $trades = Backtester::run($st, $s, Market::spread($b['symbol']), $from, $to);
        $stats = Stats::fromR(array_column($trades, 'r'));
        return ['trades' => $trades, 'stats' => $stats, 'matches' => $stats['trades'] === (int) $b['trades']];
    }
}
