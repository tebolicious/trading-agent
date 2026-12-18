<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * "Breakout trading" from the ACY article: a candle closes beyond the N-bar range on higher volume than the previous
 * `vol_n` candles; wait for price to come back to the broken level (the retest) and enter on the bounce.
 * Needs real volume on every bar involved (Exness tick volume); with no volume it never signals, instead of guessing.
 */
final class VolumeBreakoutRetest extends Strategy
{
    public static function name(): string
    {
        return 'Volume breakout + retest';
    }

    public static function describe(): string
    {
        return 'Close beyond the N-bar range on above-average volume, then enter on the bounce from the retest of the broken level. Stop beyond the retest swing, target R:R. Optional London/New York session filter.';
    }

    public static function defaults(): array
    {
        return ['n' => 20, 'vol_n' => 10, 'vol_mult' => 1.0, 'window' => 10, 'tol' => 0.3, 'buffer' => 0.2, 'session' => 0, 'atr' => 14, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['n' => [20, 40], 'vol_mult' => [1.0, 1.5], 'session' => [0, 1], 'rr' => [2.0, 3.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['n'] + (int) $this->p['vol_n'] + 5;
    }

    public function prepare(array $s): array
    {
        $n = count($s['c']);
        $hh = I::highest($s['h'], (int) $this->p['n']);
        $ll = I::lowest($s['l'], (int) $this->p['n']);
        $atr = I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']);
        $vn = (int) $this->p['vol_n'];
        $win = (int) $this->p['window'];
        $v = $s['v'] ?? array_fill(0, $n, 0.0);
        $sig = array_fill(0, $n, null);
        $brk = null;
        for ($i = $vn + 1; $i < $n; $i++) {
            $a = $atr[$i];
            if ($a === null || $hh[$i - 1] === null) {
                continue;
            }
            $tol = (float) $this->p['tol'] * $a;
            if ($brk !== null) {
                if ($i - $brk['i'] > $win) {
                    $brk = null;
                } elseif ($brk['dir'] === 1) {
                    $brk['ext'] = min($brk['ext'], $s['l'][$i]);
                    if ($s['c'][$i] < $brk['level'] - $tol) {
                        $brk = null;
                    } else {
                        $brk['touched'] = $brk['touched'] || $s['l'][$i] <= $brk['level'] + $tol;
                        if ($brk['touched'] && $s['c'][$i] > $s['o'][$i] && $s['c'][$i] > $brk['level']) {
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
                        if ($brk['touched'] && $s['c'][$i] < $s['o'][$i] && $s['c'][$i] < $brk['level']) {
                            $sig[$i] = ['side' => 'sell', 'stop' => $brk['ext'] + (float) $this->p['buffer'] * $a, 'level' => $brk['level']];
                            $brk = null;
                            continue;
                        }
                    }
                }
            }
            if ($brk === null) {
                $dir = $s['c'][$i] > $hh[$i - 1] ? 1 : ($s['c'][$i] < $ll[$i - 1] ? -1 : 0);
                if ($dir !== 0 && $this->volumeOk($v, $i, $vn)) {
                    if ((int) $this->p['session'] === 1) {
                        $hr = (int) gmdate('G', $s['ts'][$i]);
                        if ($hr < 7 || $hr >= 20) { continue; }   // London + New York only (UTC)
                    }
                    $brk = ['dir' => $dir, 'level' => $dir === 1 ? $hh[$i - 1] : $ll[$i - 1], 'i' => $i, 'ext' => $dir === 1 ? INF : -INF, 'touched' => false];
                }
            }
        }
        return ['atr' => $atr, 'sig' => $sig];
    }

    private function volumeOk(array $v, int $i, int $vn): bool
    {
        $sum = 0.0;
        for ($j = $i - $vn; $j < $i; $j++) {
            if ($v[$j] <= 0) { return false; }       // no real volume: do not guess
            $sum += $v[$j];
        }
        return $v[$i] > 0 && $v[$i] > (float) $this->p['vol_mult'] * ($sum / $vn);
    }

    public function bias(array $s, array $ind, int $i): array
    {
        return ['bias' => 'neutral', 'why' => 'breakout strategy: bias is set by a volume-confirmed range break'];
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
        return $this->levels($x['side'], $stop, sprintf('%s break of %s on higher volume, retested and bounced', $x['side'] === 'buy' ? 'bullish' : 'bearish', self::fmt($x['level'])));
    }
}
