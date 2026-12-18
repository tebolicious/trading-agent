<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * Combined setup: only trade when three things align.
 *  1. Trend:     price on the trend side of the 200 EMA (buys above, sells below)
 *  2. Liquidity: a sweep of the previous N-bar low (for buys) that closes back above it
 *                -> the pullback hunted stops and was rejected
 *  3. Momentum:  RSI dipped below rsi_lo during the sweep and is now turning up
 * Stop beyond the sweep, target R:R.
 */
final class TrendSweepRsi extends Strategy
{
    public static function name(): string
    {
        return 'Trend + liquidity sweep + RSI';
    }

    public static function describe(): string
    {
        return 'With the 200 EMA trend: a sweep of the recent low (high) that closes back inside, while RSI is oversold (overbought) and turning. Stop beyond the sweep.';
    }

    public static function defaults(): array
    {
        return ['trend' => 200, 'lookback' => 20, 'rsi' => 14, 'rsi_lo' => 40, 'atr' => 14, 'buffer' => 0.1, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['lookback' => [10, 20, 50], 'rsi_lo' => [30, 40, 50], 'buffer' => [0.1, 0.3], 'rr' => [2.0, 3.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['trend'] + 5;
    }

    public function prepare(array $s): array
    {
        $n = (int) $this->p['lookback'];
        return [
            'et' => I::ema($s['c'], (int) $this->p['trend']),
            'hh' => I::highest($s['h'], $n),
            'll' => I::lowest($s['l'], $n),
            'rsi' => I::rsi($s['c'], (int) $this->p['rsi']),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
        ];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        $et = $ind['et'][$i];
        if ($et === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        return $s['c'][$i] > $et
            ? ['bias' => 'bull', 'why' => 'price above EMA' . $this->p['trend']]
            : ['bias' => 'bear', 'why' => 'price below EMA' . $this->p['trend']];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($i < 2 || $ind['et'][$i] === null || $ind['ll'][$i - 1] === null || $ind['rsi'][$i - 1] === null || $ind['atr'][$i] === null) {
            return null;
        }
        $c = $s['c'][$i];
        $et = $ind['et'][$i];
        $rsi = $ind['rsi'];
        $atr = $ind['atr'][$i];
        $buf = (float) $this->p['buffer'] * $atr;
        $lo = $ind['ll'][$i - 1];
        $hi = $ind['hh'][$i - 1];
        $rsiDip = min($rsi[$i], $rsi[$i - 1]);
        $rsiPeak = max($rsi[$i], $rsi[$i - 1]);

        if ($c > $et && $s['l'][$i] < $lo && $c > $lo && $rsiDip < $this->p['rsi_lo'] && $rsi[$i] > $rsi[$i - 1]) {
            $stop = $c - ($s['l'][$i] - $buf);
            return $stop > 0 ? $this->levels('buy', $stop, sprintf('uptrend; swept %d-bar low %s and closed back above; RSI %.1f turning up from %.1f', $this->p['lookback'], self::fmt($lo), $rsi[$i], $rsiDip)) : null;
        }
        if ($c < $et && $s['h'][$i] > $hi && $c < $hi && $rsiPeak > 100 - $this->p['rsi_lo'] && $rsi[$i] < $rsi[$i - 1]) {
            $stop = ($s['h'][$i] + $buf) - $c;
            return $stop > 0 ? $this->levels('sell', $stop, sprintf('downtrend; swept %d-bar high %s and closed back below; RSI %.1f turning down from %.1f', $this->p['lookback'], self::fmt($hi), $rsi[$i], $rsiPeak)) : null;
        }
        return null;
    }
}
