<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;
use TA\Session;

/**
 * "Daily momentum scalper" as specified in the proposal we were given (parameters fixed in advance, nothing tuned):
 *   1. Asian session high/low are the levels.
 *   2. London / New York morning: a 5-minute candle CLOSES beyond a level (first break of that level each day).
 *   3. Wait for price to come back to the broken level (retest) without closing back through it.
 *   4. Momentum confirmation on the bounce candle: it closes in the trade direction beyond the level, RSI is on the
 *      right side of 50, the close is on the right side of the 5-minute EMA, and the completed 15-minute close is on
 *      the right side of the 15-minute EMA (trend filter).
 *   5. Stop beyond the retest swing, target 1.5 x risk, time exit at the end of the New York morning.
 * Both directions, one setup per level per day, so a pair gives at most two trades a day.
 */
final class SessionRetestScalper extends Strategy
{
    public static function name(): string
    {
        return 'Session retest scalper';
    }

    public static function describe(): string
    {
        return 'Asian-range breakout on a 5-minute close, then a retest of the level, entered on a momentum-confirmed bounce (RSI, 5m EMA, 15m EMA trend). Stop beyond the retest swing, target 1.5R, out by the end of the New York morning.';
    }

    public static function defaults(): array
    {
        return ['range_start' => 0, 'range_end' => 7, 'entry_start' => 8, 'entry_end' => 16, 'exit_hour' => 17.5,
                'window' => 24, 'tol' => 0.3, 'buffer' => 0.2, 'rsi' => 14, 'ema' => 20, 'htf_ema' => 50, 'atr' => 14, 'rr' => 1.5];
    }

    public static function grid(): array
    {
        return ['rr' => [1.5]];   // nothing to tune: the design is fixed in advance
    }

    public function warmup(): int
    {
        return 400;
    }

    public function prepare(array $s): array
    {
        $n = count($s['c']);
        $r = Session::asianRange($s, (float) $this->p['range_start'], (float) $this->p['range_end']);
        $atr = I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']);
        $rsi = I::rsi($s['c'], (int) $this->p['rsi']);
        $ema = I::ema($s['c'], (int) $this->p['ema']);
        [$he, $hc] = I::htfEma($s['ts'], $s['c'], 900, (int) $this->p['htf_ema']);
        $sig = array_fill(0, $n, null);
        $win = (int) $this->p['window'];
        $es = (float) $this->p['entry_start'];
        $ee = (float) $this->p['entry_end'];
        $day = null;
        $used = ['up' => false, 'dn' => false];
        $watch = null;   // one level being retested at a time
        for ($i = 1; $i < $n; $i++) {
            if ($r['day'][$i] !== $day) {
                $day = $r['day'][$i];
                $used = ['up' => false, 'dn' => false];
                $watch = null;
            }
            $a = $atr[$i];
            $hi = $r['rhi'][$i];
            $lo = $r['rlo'][$i];
            $h = $r['lh'][$i];
            if ($a === null || $hi === null || $rsi[$i] === null || $ema[$i] === null || $he[$i] === null || $h < $es || $h >= $ee) {
                continue;
            }
            $tol = (float) $this->p['tol'] * $a;
            $c = $s['c'][$i];

            if ($watch !== null) {
                if ($i - $watch['i'] > $win) {
                    $watch = null;
                } elseif ($watch['dir'] === 1) {
                    $watch['ext'] = min($watch['ext'], $s['l'][$i]);
                    if ($c < $watch['level'] - $tol) {
                        $watch = null;                                   // the breakout failed
                    } else {
                        $watch['touched'] = $watch['touched'] || $s['l'][$i] <= $watch['level'] + $tol;
                        if ($watch['touched'] && $c > $s['o'][$i] && $c > $watch['level'] && $rsi[$i] > 50 && $c > $ema[$i] && $hc[$i] > $he[$i]) {
                            $sig[$i] = ['side' => 'buy', 'stop' => $watch['ext'] - (float) $this->p['buffer'] * $a, 'level' => $watch['level']];
                            $watch = null;
                            continue;
                        }
                    }
                } else {
                    $watch['ext'] = max($watch['ext'], $s['h'][$i]);
                    if ($c > $watch['level'] + $tol) {
                        $watch = null;
                    } else {
                        $watch['touched'] = $watch['touched'] || $s['h'][$i] >= $watch['level'] - $tol;
                        if ($watch['touched'] && $c < $s['o'][$i] && $c < $watch['level'] && $rsi[$i] < 50 && $c < $ema[$i] && $hc[$i] < $he[$i]) {
                            $sig[$i] = ['side' => 'sell', 'stop' => $watch['ext'] + (float) $this->p['buffer'] * $a, 'level' => $watch['level']];
                            $watch = null;
                            continue;
                        }
                    }
                }
            }
            if ($watch === null) {
                if (!$used['up'] && $c > $hi) {
                    $used['up'] = true;
                    $watch = ['dir' => 1, 'level' => $hi, 'i' => $i, 'ext' => INF, 'touched' => false];
                } elseif (!$used['dn'] && $c < $lo) {
                    $used['dn'] = true;
                    $watch = ['dir' => -1, 'level' => $lo, 'i' => $i, 'ext' => -INF, 'touched' => false];
                }
            }
        }
        return $r + ['atr' => $atr, 'sig' => $sig];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        if ($ind['rhi'][$i] === null) {
            return ['bias' => 'neutral', 'why' => 'building the Asian range'];
        }
        $c = $s['c'][$i];
        $pos = $c > $ind['rhi'][$i] ? 'above' : ($c < $ind['rlo'][$i] ? 'below' : 'inside');
        return ['bias' => $pos === 'above' ? 'bull' : ($pos === 'below' ? 'bear' : 'neutral'),
            'why' => sprintf('Asian range %s-%s, price %s', self::fmt($ind['rlo'][$i]), self::fmt($ind['rhi'][$i]), $pos)];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        $x = $ind['sig'][$i] ?? null;
        $a = $ind['atr'][$i];
        if ($x === null || $a === null) {
            return null;
        }
        $c = $s['c'][$i];
        $stop = $x['side'] === 'buy' ? $c - $x['stop'] : $x['stop'] - $c;
        if ($stop < 0.3 * $a || $stop > 5 * $a) {
            return null;
        }
        $sig = $this->levels($x['side'], $stop, sprintf('%s break of the Asian %s %s, retested; momentum confirmed (RSI, 5m and 15m EMA)',
            $x['side'] === 'buy' ? 'bullish' : 'bearish', $x['side'] === 'buy' ? 'high' : 'low', self::fmt($x['level'])));
        return $sig + ['exit_ts' => Session::londonTs($ind['day'][$i], (float) $this->p['exit_hour'])];
    }
}
