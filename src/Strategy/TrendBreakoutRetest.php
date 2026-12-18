<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Backtester;
use TA\Indicators as I;

/**
 * Trend-following breakout with retest (multi-timeframe).
 *  1. Direction: higher-timeframe trend (H1 EMA for M5/M15 entries, H4 EMA for H1)
 *  2. Breakout:  a close beyond the previous N-bar high (in the trend direction)
 *  3. Retest:    within `window` bars price comes back to the broken level
 *                (within tol x ATR) without closing back through it
 *  4. Confirm:   a candle closes in the trend direction beyond the previous candle
 *  Stop beyond the retest swing; target R:R. Failed breakouts are discarded.
 */
final class TrendBreakoutRetest extends Strategy
{
    public static function name(): string
    {
        return 'Trend breakout + retest (MTF)';
    }

    public static function describe(): string
    {
        return 'Higher-timeframe trend; breakout of the N-bar high/low, then a retest of the broken level and a confirmation candle. Stop beyond the retest swing, target R:R.';
    }

    public static function defaults(): array
    {
        return ['n' => 20, 'htf_ema' => 200, 'window' => 12, 'tol' => 0.2, 'buffer' => 0.1, 'atr' => 14, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['n' => [20, 50], 'htf_ema' => [50, 200], 'window' => [6, 12], 'tol' => [0.1, 0.3], 'rr' => [1.5, 2.0, 3.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['n'] + 20;
    }

    public static function htfSeconds(array $s): int
    {
        return Backtester::barSeconds($s) >= 3600 ? 14400 : 3600;
    }

    public function prepare(array $s): array
    {
        $n = count($s['c']);
        [$he, $hc] = I::htfEma($s['ts'], $s['c'], self::htfSeconds($s), (int) $this->p['htf_ema']);
        $hh = I::highest($s['h'], (int) $this->p['n']);
        $ll = I::lowest($s['l'], (int) $this->p['n']);
        $atr = I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']);
        $sig = array_fill(0, $n, null);
        $brk = null;
        $win = (int) $this->p['window'];
        for ($i = 1; $i < $n; $i++) {
            $a = $atr[$i];
            if ($a === null) {
                continue;
            }
            $tol = (float) $this->p['tol'] * $a;
            if ($brk !== null) {
                if ($i - $brk['i'] > $win) {
                    $brk = null;
                } elseif ($brk['dir'] === 1) {
                    $brk['ext'] = min($brk['ext'], $s['l'][$i]);
                    if ($s['c'][$i] < $brk['level'] - $tol) {
                        $brk = null; // breakout failed
                    } else {
                        $brk['touched'] = $brk['touched'] || $s['l'][$i] <= $brk['level'] + $tol;
                        if ($brk['touched'] && $s['c'][$i] > $s['o'][$i] && $s['c'][$i] > $s['h'][$i - 1]) {
                            $sig[$i] = ['side' => 'buy', 'stop' => $brk['ext'] - (float) $this->p['buffer'] * $a, 'level' => $brk['level']];
                            $brk = null;
                            continue;
                        }
                    }
                } else {
                    $brk['ext'] = max($brk['ext'], $s['h'][$i]);
                    if ($s['c'][$i] > $brk['level'] + $tol) {
                        $brk = null;
                    } else {
                        $brk['touched'] = $brk['touched'] || $s['h'][$i] >= $brk['level'] - $tol;
                        if ($brk['touched'] && $s['c'][$i] < $s['o'][$i] && $s['c'][$i] < $s['l'][$i - 1]) {
                            $sig[$i] = ['side' => 'sell', 'stop' => $brk['ext'] + (float) $this->p['buffer'] * $a, 'level' => $brk['level']];
                            $brk = null;
                            continue;
                        }
                    }
                }
            }
            if ($brk === null && $hh[$i - 1] !== null && $he[$i] !== null) {
                if ($hc[$i] > $he[$i] && $s['c'][$i] > $hh[$i - 1]) {
                    $brk = ['dir' => 1, 'level' => $hh[$i - 1], 'i' => $i, 'ext' => INF, 'touched' => false];
                } elseif ($hc[$i] < $he[$i] && $s['c'][$i] < $ll[$i - 1]) {
                    $brk = ['dir' => -1, 'level' => $ll[$i - 1], 'i' => $i, 'ext' => -INF, 'touched' => false];
                }
            }
        }
        return ['he' => $he, 'hc' => $hc, 'atr' => $atr, 'sig' => $sig];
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
        $x = $ind['sig'][$i];
        $a = $ind['atr'][$i];
        if ($x === null || $a === null) {
            return null;
        }
        $c = $s['c'][$i];
        $stop = $x['side'] === 'buy' ? $c - $x['stop'] : $x['stop'] - $c;
        if ($stop < 0.3 * $a || $stop > 5 * $a) {
            return null;
        }
        return $this->levels($x['side'], $stop, sprintf('%s breakout of %s retested and confirmed (%s)', $x['side'] === 'buy' ? 'bullish' : 'bearish', self::fmt($x['level']), $this->bias($s, $ind, $i)['why']));
    }
}
