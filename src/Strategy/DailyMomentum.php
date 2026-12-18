<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * Time-series momentum (trend following on daily candles).
 * Identify: has the market gone up or down over the last `lookback` days?
 * Predict:  trends persist: go with the direction while price agrees with the EMA.
 * Exit:     wide ATR stop, target, or after `hold` trading days (then re-evaluate).
 */
final class DailyMomentum extends Strategy
{
    public static function name(): string
    {
        return 'Daily momentum';
    }

    public static function describe(): string
    {
        return 'Trend following on daily candles: trade in the direction of the last 1-6 months when price agrees with the EMA; wide ATR stop, re-evaluate after a fixed holding period.';
    }

    public static function defaults(): array
    {
        return ['lookback' => 60, 'ema' => 50, 'atr' => 20, 'sl_atr' => 3.0, 'rr' => 2.0, 'hold' => 20];
    }

    public static function grid(): array
    {
        return ['lookback' => [20, 60, 120], 'ema' => [50, 100], 'sl_atr' => [2.0, 3.0], 'rr' => [2.0, 3.0], 'hold' => [10, 20]];
    }

    public function warmup(): int
    {
        return max((int) $this->p['lookback'], (int) $this->p['ema']) + 5;
    }

    public function prepare(array $s): array
    {
        return [
            'ema' => I::ema($s['c'], (int) $this->p['ema']),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
        ];
    }

    private function mom(array $s, int $i): ?float
    {
        $lb = (int) $this->p['lookback'];
        return $i >= $lb ? $s['c'][$i] / $s['c'][$i - $lb] - 1 : null;
    }

    public function bias(array $s, array $ind, int $i): array
    {
        $m = $this->mom($s, $i);
        $e = $ind['ema'][$i];
        if ($m === null || $e === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        $c = $s['c'][$i];
        $bias = ($m > 0 && $c > $e) ? 'bull' : (($m < 0 && $c < $e) ? 'bear' : 'neutral');
        return ['bias' => $bias, 'why' => sprintf('%d-day change %+.2f%%, price %s EMA%d', $this->p['lookback'], 100 * $m, $c > $e ? 'above' : 'below', $this->p['ema'])];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        $atr = $ind['atr'][$i];
        if ($atr === null) {
            return null;
        }
        $b = $this->bias($s, $ind, $i);
        if ($b['bias'] === 'neutral') {
            return null;
        }
        // hold N trading days ~ N * 7/5 calendar days
        $exitTs = $s['ts'][$i] + (int) round($this->p['hold'] * 86400 * 7 / 5) + 86400;
        return $this->levels($b['bias'] === 'bull' ? 'buy' : 'sell', (float) $this->p['sl_atr'] * $atr, 'momentum: ' . $b['why']) + ['exit_ts' => $exitTs];
    }
}
