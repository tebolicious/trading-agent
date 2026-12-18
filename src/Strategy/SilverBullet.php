<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;
use TA\Session;

/**
 * ICT "Silver Bullet" (popular on YouTube), rules-based version:
 *  1. Time window: 10:00-11:00 New York (= 15:00-16:00 London most of the year)
 *  2. Liquidity sweep: price takes out the previous N-bar low (high) and closes back inside
 *  3. Displacement: within `window` bars a fair value gap (FVG) forms in the reversal
 *     direction: low[j] > high[j-2] (bullish) / high[j] < low[j-2] (bearish)
 *  4. Entry: price retraces into the FVG and the bar closes back out of it in
 *     the reversal direction
 *  Stop beyond the sweep extreme, target R:R (ICT commonly uses 2R).
 *  window_on = 0 tests the same pattern at any hour (to see if the time window matters).
 */
final class SilverBullet extends Strategy
{
    public static function name(): string
    {
        return 'ICT Silver Bullet (sweep + FVG)';
    }

    public static function describe(): string
    {
        return 'ICT model: in the 10-11 AM New York window, a liquidity sweep followed by a fair value gap; enter on the FVG retrace, stop beyond the sweep, target 2R.';
    }

    public static function defaults(): array
    {
        return ['lookback' => 20, 'window' => 10, 'win_start' => 15, 'win_end' => 16, 'window_on' => 1, 'buffer' => 0.1, 'atr' => 14, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['lookback' => [10, 20, 40], 'window' => [6, 12], 'window_on' => [0, 1], 'rr' => [1.5, 2.0, 3.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['lookback'] + 20;
    }

    public function prepare(array $s): array
    {
        $n = count($s['c']);
        $L = (int) $this->p['lookback'];
        $ll = I::lowest($s['l'], $L);
        $hh = I::highest($s['h'], $L);
        $atr = I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']);
        $sig = array_fill(0, $n, null);
        $sweep = null;   // ['dir', 'ext', 'i']
        $fvg = null;     // ['dir', 'top', 'bot', 'ext']
        $w = (int) $this->p['window'];
        for ($i = 2; $i < $n; $i++) {
            if ($ll[$i - 1] === null || $atr[$i] === null) {
                continue;
            }
            [, $lh] = Session::london($s['ts'][$i]);
            $inWin = !$this->p['window_on'] || ($lh >= $this->p['win_start'] && $lh < $this->p['win_end']);

            // 4. entry on retrace into an open FVG
            if ($fvg !== null) {
                if ($i - $fvg['i'] > $w) {
                    $fvg = null;
                } elseif ($fvg['dir'] === 1 && $s['l'][$i] <= $fvg['top'] && $s['c'][$i] > $fvg['top'] && $inWin) {
                    $sig[$i] = ['side' => 'buy', 'stop' => $fvg['ext'] - (float) $this->p['buffer'] * $atr[$i]];
                    $fvg = null;
                    continue;
                } elseif ($fvg['dir'] === -1 && $s['h'][$i] >= $fvg['bot'] && $s['c'][$i] < $fvg['bot'] && $inWin) {
                    $sig[$i] = ['side' => 'sell', 'stop' => $fvg['ext'] + (float) $this->p['buffer'] * $atr[$i]];
                    $fvg = null;
                    continue;
                } elseif (($fvg['dir'] === 1 && $s['c'][$i] < $fvg['ext']) || ($fvg['dir'] === -1 && $s['c'][$i] > $fvg['ext'])) {
                    $fvg = null; // swept level broken: invalid
                }
            }
            // 3. displacement FVG after a sweep
            if ($sweep !== null) {
                if ($i - $sweep['i'] > $w) {
                    $sweep = null;
                } elseif ($sweep['dir'] === 1 && $s['l'][$i] > $s['h'][$i - 2]) {
                    $fvg = ['dir' => 1, 'top' => $s['l'][$i], 'bot' => $s['h'][$i - 2], 'ext' => $sweep['ext'], 'i' => $i];
                    $sweep = null;
                } elseif ($sweep['dir'] === -1 && $s['h'][$i] < $s['l'][$i - 2]) {
                    $fvg = ['dir' => -1, 'top' => $s['l'][$i - 2], 'bot' => $s['h'][$i], 'ext' => $sweep['ext'], 'i' => $i];
                    $sweep = null;
                }
            }
            // 2. liquidity sweep
            if ($s['l'][$i] < $ll[$i - 1] && $s['c'][$i] > $ll[$i - 1]) {
                $sweep = ['dir' => 1, 'ext' => $s['l'][$i], 'i' => $i];
            } elseif ($s['h'][$i] > $hh[$i - 1] && $s['c'][$i] < $hh[$i - 1]) {
                $sweep = ['dir' => -1, 'ext' => $s['h'][$i], 'i' => $i];
            }
        }
        return ['atr' => $atr, 'sig' => $sig];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        return ['bias' => 'neutral', 'why' => 'waiting for sweep + FVG'];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        $x = $ind['sig'][$i];
        if ($x === null) {
            return null;
        }
        $c = $s['c'][$i];
        $stop = $x['side'] === 'buy' ? $c - $x['stop'] : $x['stop'] - $c;
        if ($stop <= 0 || $stop > 6 * $ind['atr'][$i]) {
            return null;
        }
        return $this->levels($x['side'], $stop, 'liquidity sweep, then fair value gap retrace' . ($this->p['window_on'] ? ' in the 10-11 AM NY window' : ''));
    }
}
