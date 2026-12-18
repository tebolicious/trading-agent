<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * Liquidity sweep in the direction of the higher-timeframe trend.
 * H1 trend up (H4 when trading H1 candles) -> only buy sweeps of the recent low
 * that close back above it (with an optional rejection-candle confirmation).
 * Stop beyond the sweep, target R:R.
 */
final class TrendSweepHtf extends Strategy
{
    public static function name(): string
    {
        return 'Trend + liquidity sweep (MTF)';
    }

    public static function describe(): string
    {
        return 'Higher-timeframe trend filter; buy sweeps of the recent low that close back above it in an uptrend (sell sweeps of the high in a downtrend). Stop beyond the sweep.';
    }

    public static function defaults(): array
    {
        return ['lookback' => 20, 'htf_ema' => 200, 'confirm' => 1, 'buffer' => 0.1, 'atr' => 14, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['lookback' => [10, 20, 50], 'htf_ema' => [50, 200], 'confirm' => [0, 1], 'buffer' => [0.1, 0.3], 'rr' => [1.5, 2.0, 3.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['lookback'] + 20;
    }

    public function prepare(array $s): array
    {
        [$he, $hc] = I::htfEma($s['ts'], $s['c'], TrendBreakoutRetest::htfSeconds($s), (int) $this->p['htf_ema']);
        $n = (int) $this->p['lookback'];
        return [
            'he' => $he, 'hc' => $hc,
            'hh' => I::highest($s['h'], $n),
            'll' => I::lowest($s['l'], $n),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
        ];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        if ($ind['he'][$i] === null) {
            return ['bias' => 'neutral', 'why' => 'not enough higher-timeframe data'];
        }
        $up = $ind['hc'][$i] > $ind['he'][$i];
        return ['bias' => $up ? 'bull' : 'bear', 'why' => sprintf('higher-timeframe close %s EMA%d', $up ? 'above' : 'below', $this->p['htf_ema'])];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($i < 2 || $ind['he'][$i] === null || $ind['ll'][$i - 1] === null || $ind['atr'][$i] === null) {
            return null;
        }
        [$o, $h, $l, $c] = [$s['o'][$i], $s['h'][$i], $s['l'][$i], $s['c'][$i]];
        $a = $ind['atr'][$i];
        $buf = (float) $this->p['buffer'] * $a;
        $mid = ($h + $l) / 2;
        $up = $ind['hc'][$i] > $ind['he'][$i];
        $lo = $ind['ll'][$i - 1];
        $hi = $ind['hh'][$i - 1];
        if ($up && $l < $lo && $c > $lo && (!$this->p['confirm'] || ($c > $o && $c > $mid))) {
            $stop = $c - ($l - $buf);
            return $stop > 0 ? $this->levels('buy', $stop, sprintf('uptrend (%s); swept %d-bar low %s and closed back above', $this->bias($s, $ind, $i)['why'], $this->p['lookback'], self::fmt($lo))) : null;
        }
        if (!$up && $h > $hi && $c < $hi && (!$this->p['confirm'] || ($c < $o && $c < $mid))) {
            $stop = ($h + $buf) - $c;
            return $stop > 0 ? $this->levels('sell', $stop, sprintf('downtrend (%s); swept %d-bar high %s and closed back below', $this->bias($s, $ind, $i)['why'], $this->p['lookback'], self::fmt($hi))) : null;
        }
        return null;
    }
}
