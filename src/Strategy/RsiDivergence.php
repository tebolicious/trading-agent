<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * RSI divergence with price confirmation.
 *  Bullish: price makes a lower swing low but RSI makes a higher low, and the
 *  first swing's RSI was weak (below rsi_lvl). Enter when price closes above
 *  the high of the second swing-low candle (confirmation). Stop below that low.
 *  Optional ADX filter avoids fading very strong trends. Mirror for bearish.
 *  Swing points need `k` bars on each side, so they are only used k bars later
 *  (no look-ahead).
 */
final class RsiDivergence extends Strategy
{
    public static function name(): string
    {
        return 'RSI divergence';
    }

    public static function describe(): string
    {
        return 'Lower low in price with a higher low in RSI (or the reverse at highs), confirmed by a close beyond the swing candle. Stop beyond the swing; ADX filter avoids strong trends.';
    }

    public static function defaults(): array
    {
        return ['rsi' => 14, 'k' => 3, 'max_gap' => 40, 'rsi_lvl' => 40, 'adx' => 14, 'adx_max' => 25, 'atr' => 14, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['k' => [3, 5], 'rsi_lvl' => [35, 50], 'adx_max' => [25, 100], 'rr' => [2.0, 3.0]];
    }

    public function warmup(): int
    {
        return 2 * (int) $this->p['adx'] + (int) $this->p['max_gap'] + 10;
    }

    public function prepare(array $s): array
    {
        $n = count($s['c']);
        $k = (int) $this->p['k'];
        $pl = $ph = [];
        for ($j = $k; $j < $n - $k; $j++) {
            $isL = $isH = true;
            for ($d = 1; $d <= $k; $d++) {
                if ($s['l'][$j] > $s['l'][$j - $d] || $s['l'][$j] >= $s['l'][$j + $d]) {
                    $isL = false;
                }
                if ($s['h'][$j] < $s['h'][$j - $d] || $s['h'][$j] <= $s['h'][$j + $d]) {
                    $isH = false;
                }
            }
            if ($isL) {
                $pl[] = $j;
            }
            if ($isH) {
                $ph[] = $j;
            }
        }
        return [
            'rsi' => I::rsi($s['c'], (int) $this->p['rsi']),
            'adx' => I::adx($s['h'], $s['l'], $s['c'], (int) $this->p['adx']),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
            'pl' => $pl,
            'ph' => $ph,
        ];
    }

    /** Last two pivots confirmed by bar $i (pivot j is known at j + k). */
    private function lastTwo(array $piv, int $i): ?array
    {
        $k = (int) $this->p['k'];
        $out = [];
        for ($x = count($piv) - 1; $x >= 0 && count($out) < 2; $x--) {
            if ($piv[$x] + $k <= $i) {
                $out[] = $piv[$x];
            }
            if ($piv[$x] < $i - 3 * $this->p['max_gap']) {
                break;
            }
        }
        return count($out) === 2 ? [$out[1], $out[0]] : null;
    }

    public function bias(array $s, array $ind, int $i): array
    {
        $adx = $ind['adx'][$i];
        return ['bias' => 'neutral', 'why' => $adx === null ? 'not enough data' : sprintf('ADX %.1f, RSI %.1f', $adx, $ind['rsi'][$i])];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        $adx = $ind['adx'][$i];
        $atr = $ind['atr'][$i];
        if ($adx === null || $atr === null || $adx > $this->p['adx_max']) {
            return null;
        }
        $k = (int) $this->p['k'];
        $c = $s['c'][$i];
        $rsi = $ind['rsi'];
        // Bullish divergence
        if ($pair = $this->lastTwo($ind['pl'], $i)) {
            [$p1, $p2] = $pair;
            $fresh = $i - $p2 <= $k + 10 && $p2 - $p1 <= $this->p['max_gap'] && $p2 - $p1 > $k;
            if ($fresh && $rsi[$p1] !== null && $s['l'][$p2] < $s['l'][$p1] && $rsi[$p2] > $rsi[$p1] && $rsi[$p1] < $this->p['rsi_lvl']
                && $c > $s['h'][$p2] && $this->firstCross($s, $p2, $i, 'up')) {
                $stop = $c - ($s['l'][$p2] - 0.1 * $atr);
                return $stop > 0 ? $this->levels('buy', $stop, sprintf('bullish divergence: price low %s < %s but RSI %.1f > %.1f; confirmed', self::fmt($s['l'][$p2]), self::fmt($s['l'][$p1]), $rsi[$p2], $rsi[$p1])) : null;
            }
        }
        // Bearish divergence
        if ($pair = $this->lastTwo($ind['ph'], $i)) {
            [$p1, $p2] = $pair;
            $fresh = $i - $p2 <= $k + 10 && $p2 - $p1 <= $this->p['max_gap'] && $p2 - $p1 > $k;
            if ($fresh && $rsi[$p1] !== null && $s['h'][$p2] > $s['h'][$p1] && $rsi[$p2] < $rsi[$p1] && $rsi[$p1] > 100 - $this->p['rsi_lvl']
                && $c < $s['l'][$p2] && $this->firstCross($s, $p2, $i, 'down')) {
                $stop = ($s['h'][$p2] + 0.1 * $atr) - $c;
                return $stop > 0 ? $this->levels('sell', $stop, sprintf('bearish divergence: price high %s > %s but RSI %.1f < %.1f; confirmed', self::fmt($s['h'][$p2]), self::fmt($s['h'][$p1]), $rsi[$p2], $rsi[$p1])) : null;
            }
        }
        return null;
    }

    /** True if bar i is the first close beyond the swing candle's high/low since the swing. */
    private function firstCross(array $s, int $p2, int $i, string $dir): bool
    {
        for ($j = $p2 + 1; $j < $i; $j++) {
            if ($dir === 'up' ? $s['c'][$j] > $s['h'][$p2] : $s['c'][$j] < $s['l'][$p2]) {
                return false;
            }
        }
        return true;
    }
}
