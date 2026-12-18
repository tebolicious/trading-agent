<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * Trend following, textbook version:
 *  - 200 EMA sets the trend (price and 50 EMA above it = buys only)
 *  - wait for a pullback to the 50 EMA
 *  - enter when price confirms continuation (close beyond the previous candle)
 *  - stop beyond the recent swing low/high, target >= 2R
 */
final class TrendSwingPullback extends Strategy
{
    public static function name(): string
    {
        return 'Trend pullback (200/50 EMA, swing stop)';
    }

    public static function describe(): string
    {
        return '200 EMA trend filter; buy pullbacks to the 50 EMA once price closes above the previous candle high (mirror for sells). Stop beyond the swing low/high.';
    }

    public static function defaults(): array
    {
        return ['trend' => 200, 'mid' => 50, 'atr' => 14, 'swing' => 10, 'pb' => 5, 'tol' => 0.25, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['swing' => [5, 10, 20], 'pb' => [3, 6], 'tol' => [0.0, 0.5], 'rr' => [2.0, 3.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['trend'] + 5;
    }

    public function prepare(array $s): array
    {
        return [
            'et' => I::ema($s['c'], (int) $this->p['trend']),
            'em' => I::ema($s['c'], (int) $this->p['mid']),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
            'll' => I::lowest($s['l'], (int) $this->p['swing']),
            'hh' => I::highest($s['h'], (int) $this->p['swing']),
            'pbl' => I::lowest($s['l'], (int) $this->p['pb']),
            'pbh' => I::highest($s['h'], (int) $this->p['pb']),
        ];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        $et = $ind['et'][$i];
        $em = $ind['em'][$i];
        if ($et === null || $em === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        $c = $s['c'][$i];
        if ($c > $et && $em > $et) {
            return ['bias' => 'bull', 'why' => 'price and EMA50 above EMA200'];
        }
        if ($c < $et && $em < $et) {
            return ['bias' => 'bear', 'why' => 'price and EMA50 below EMA200'];
        }
        return ['bias' => 'neutral', 'why' => 'mixed: price/EMA50 on different sides of EMA200'];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($i < 1 || $ind['atr'][$i] === null || $ind['ll'][$i] === null || $ind['pbl'][$i] === null) {
            return null;
        }
        $b = $this->bias($s, $ind, $i)['bias'];
        $atr = $ind['atr'][$i];
        $em = $ind['em'][$i];
        $tol = (float) $this->p['tol'] * $atr;
        $c = $s['c'][$i];
        if ($b === 'bull' && $ind['pbl'][$i] <= $em + $tol && $c > $em && $c > $s['h'][$i - 1]) {
            $stop = $c - ($ind['ll'][$i] - 0.1 * $atr);
            if ($stop < 0.5 * $atr || $stop > 5 * $atr) {
                return null;
            }
            return $this->levels('buy', $stop, sprintf('uptrend pullback to EMA50 %s, continuation close above prior high; swing low %s', self::fmt($em), self::fmt($ind['ll'][$i])));
        }
        if ($b === 'bear' && $ind['pbh'][$i] >= $em - $tol && $c < $em && $c < $s['l'][$i - 1]) {
            $stop = ($ind['hh'][$i] + 0.1 * $atr) - $c;
            if ($stop < 0.5 * $atr || $stop > 5 * $atr) {
                return null;
            }
            return $this->levels('sell', $stop, sprintf('downtrend rally to EMA50 %s, continuation close below prior low; swing high %s', self::fmt($em), self::fmt($ind['hh'][$i])));
        }
        return null;
    }
}
