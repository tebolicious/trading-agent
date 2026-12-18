<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * Liquidity sweep (stop hunt) reversal.
 *  - liquidity sits beyond the previous N-bar high / low (stop-losses)
 *  - price trades through that level, then CLOSES back inside
 *  - optional confirmation: the sweep candle itself closes in the reversal
 *    direction in its outer half (rejection)
 *  - stop beyond the sweep extreme; target R:R or the opposite liquidity level
 */
final class LiquiditySweep extends Strategy
{
    public static function name(): string
    {
        return 'Liquidity sweep reversal';
    }

    public static function describe(): string
    {
        return 'Price runs the stops beyond the previous N-bar high/low then closes back inside: trade the reversal, stop beyond the sweep, target the opposite side or R:R.';
    }

    public static function defaults(): array
    {
        return ['lookback' => 20, 'atr' => 14, 'confirm' => 1, 'buffer' => 0.1, 'rr' => 2.0, 'target_opp' => 0];
    }

    public static function grid(): array
    {
        return ['lookback' => [20, 50], 'confirm' => [0, 1], 'buffer' => [0.1, 0.3], 'rr' => [1.5, 2.0, 3.0], 'target_opp' => [0, 1]];
    }

    public function warmup(): int
    {
        return (int) $this->p['lookback'] + 20;
    }

    public function prepare(array $s): array
    {
        $n = (int) $this->p['lookback'];
        return [
            'hh' => I::highest($s['h'], $n),
            'll' => I::lowest($s['l'], $n),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
        ];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        if ($i < 1 || $ind['hh'][$i - 1] === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        return ['bias' => 'range', 'why' => sprintf('liquidity above %s and below %s', self::fmt($ind['hh'][$i - 1]), self::fmt($ind['ll'][$i - 1]))];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($i < 2 || $ind['hh'][$i - 1] === null || $ind['atr'][$i] === null) {
            return null;
        }
        $hi = $ind['hh'][$i - 1];   // previous N-bar high (excluding this bar)
        $lo = $ind['ll'][$i - 1];
        [$o, $h, $l, $c] = [$s['o'][$i], $s['h'][$i], $s['l'][$i], $s['c'][$i]];
        $atr = $ind['atr'][$i];
        $buf = (float) $this->p['buffer'] * $atr;
        $mid = ($h + $l) / 2;
        $rr = (float) $this->p['rr'];

        // Sweep of the highs -> sell
        if ($h > $hi && $c < $hi && (!$this->p['confirm'] || ($c < $o && $c < $mid))) {
            $stop = $h + $buf - $c;
            $sig = $this->levels('sell', $stop, sprintf('swept %d-bar high %s (to %s) and closed back below', $this->p['lookback'], self::fmt($hi), self::fmt($h)));
            return $this->target($sig, $c - $lo, $rr);
        }
        // Sweep of the lows -> buy
        if ($l < $lo && $c > $lo && (!$this->p['confirm'] || ($c > $o && $c > $mid))) {
            $stop = $c - ($l - $buf);
            $sig = $this->levels('buy', $stop, sprintf('swept %d-bar low %s (to %s) and closed back above', $this->p['lookback'], self::fmt($lo), self::fmt($l)));
            return $this->target($sig, $hi - $c, $rr);
        }
        return null;
    }

    /** Target = opposite liquidity level (if it offers at least rr), else fixed R:R. */
    private function target(array $sig, float $oppDist, float $rr): ?array
    {
        if ($sig['stop_dist'] <= 0) {
            return null;
        }
        if ($this->p['target_opp']) {
            if ($oppDist < $rr * $sig['stop_dist']) {
                return null; // opposite side too close: reward too small
            }
            $sig['target_dist'] = $oppDist;
            $sig['why'] .= '; target = opposite liquidity';
        }
        return $sig;
    }
}
