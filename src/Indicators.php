<?php
declare(strict_types=1);

namespace TA;

/**
 * Technical indicators. Every function takes 0-indexed float arrays and returns
 * an array of the same length with null where the value is not yet defined.
 * All are causal: value at i only uses data up to i (no look-ahead).
 */
final class Indicators
{
    public static function sma(array $v, int $p): array
    {
        $n = count($v);
        $out = array_fill(0, $n, null);
        $sum = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $sum += $v[$i];
            if ($i >= $p) {
                $sum -= $v[$i - $p];
            }
            if ($i >= $p - 1) {
                $out[$i] = $sum / $p;
            }
        }
        return $out;
    }

    public static function ema(array $v, int $p): array
    {
        $n = count($v);
        $out = array_fill(0, $n, null);
        if ($n < $p) {
            return $out;
        }
        $k = 2 / ($p + 1);
        $prev = array_sum(array_slice($v, 0, $p)) / $p;
        $out[$p - 1] = $prev;
        for ($i = $p; $i < $n; $i++) {
            $prev = $v[$i] * $k + $prev * (1 - $k);
            $out[$i] = $prev;
        }
        return $out;
    }

    /** Wilder's RSI. */
    public static function rsi(array $c, int $p = 14): array
    {
        $n = count($c);
        $out = array_fill(0, $n, null);
        if ($n <= $p) {
            return $out;
        }
        $gain = $loss = 0.0;
        for ($i = 1; $i <= $p; $i++) {
            $d = $c[$i] - $c[$i - 1];
            $d > 0 ? $gain += $d : $loss -= $d;
        }
        $ag = $gain / $p;
        $al = $loss / $p;
        $out[$p] = $al == 0.0 ? 100.0 : 100 - 100 / (1 + $ag / $al);
        for ($i = $p + 1; $i < $n; $i++) {
            $d = $c[$i] - $c[$i - 1];
            $ag = ($ag * ($p - 1) + max($d, 0)) / $p;
            $al = ($al * ($p - 1) + max(-$d, 0)) / $p;
            $out[$i] = $al == 0.0 ? 100.0 : 100 - 100 / (1 + $ag / $al);
        }
        return $out;
    }

    public static function trueRange(array $h, array $l, array $c): array
    {
        $n = count($c);
        $tr = [];
        for ($i = 0; $i < $n; $i++) {
            $tr[$i] = $i === 0
                ? $h[0] - $l[0]
                : max($h[$i] - $l[$i], abs($h[$i] - $c[$i - 1]), abs($l[$i] - $c[$i - 1]));
        }
        return $tr;
    }

    /** Wilder's Average True Range. */
    public static function atr(array $h, array $l, array $c, int $p = 14): array
    {
        $n = count($c);
        $out = array_fill(0, $n, null);
        if ($n < $p) {
            return $out;
        }
        $tr = self::trueRange($h, $l, $c);
        $prev = array_sum(array_slice($tr, 0, $p)) / $p;
        $out[$p - 1] = $prev;
        for ($i = $p; $i < $n; $i++) {
            $prev = ($prev * ($p - 1) + $tr[$i]) / $p;
            $out[$i] = $prev;
        }
        return $out;
    }

    /** Bollinger Bands: returns [mid, upper, lower]. */
    public static function bollinger(array $c, int $p = 20, float $mult = 2.0): array
    {
        $n = count($c);
        $mid = self::sma($c, $p);
        $up = $lo = array_fill(0, $n, null);
        for ($i = $p - 1; $i < $n; $i++) {
            $m = $mid[$i];
            $var = 0.0;
            for ($j = $i - $p + 1; $j <= $i; $j++) {
                $var += ($c[$j] - $m) ** 2;
            }
            $sd = sqrt($var / $p);
            $up[$i] = $m + $mult * $sd;
            $lo[$i] = $m - $mult * $sd;
        }
        return [$mid, $up, $lo];
    }

    /** Wilder's ADX (trend strength, 0-100). */
    public static function adx(array $h, array $l, array $c, int $p = 14): array
    {
        $n = count($c);
        $out = array_fill(0, $n, null);
        if ($n < 2 * $p + 1) {
            return $out;
        }
        $tr = self::trueRange($h, $l, $c);
        $sTr = $sP = $sM = 0.0;
        $dx = array_fill(0, $n, null);
        for ($i = 1; $i < $n; $i++) {
            $up = $h[$i] - $h[$i - 1];
            $down = $l[$i - 1] - $l[$i];
            $pdm = ($up > $down && $up > 0) ? $up : 0.0;
            $mdm = ($down > $up && $down > 0) ? $down : 0.0;
            if ($i <= $p) {
                $sTr += $tr[$i];
                $sP += $pdm;
                $sM += $mdm;
                if ($i < $p) {
                    continue;
                }
            } else {
                $sTr = $sTr - $sTr / $p + $tr[$i];
                $sP = $sP - $sP / $p + $pdm;
                $sM = $sM - $sM / $p + $mdm;
            }
            if ($sTr <= 0) {
                $dx[$i] = 0.0;
                continue;
            }
            $pdi = 100 * $sP / $sTr;
            $mdi = 100 * $sM / $sTr;
            $dx[$i] = ($pdi + $mdi) == 0.0 ? 0.0 : 100 * abs($pdi - $mdi) / ($pdi + $mdi);
        }
        $first = 2 * $p - 1;
        $sum = 0.0;
        for ($i = $p; $i <= $first; $i++) {
            $sum += $dx[$i];
        }
        $prev = $sum / $p;
        $out[$first] = $prev;
        for ($i = $first + 1; $i < $n; $i++) {
            $prev = ($prev * ($p - 1) + $dx[$i]) / $p;
            $out[$i] = $prev;
        }
        return $out;
    }

    /**
     * Higher-timeframe EMA mapped onto lower-timeframe bars, e.g. the H1 EMA200
     * on M15 candles. Bar i only sees COMPLETED higher-timeframe candles (no
     * look-ahead). Returns [htfEma[], htfClose[]].
     */
    public static function htfEma(array $ts, array $c, int $htfSec, int $p): array
    {
        $n = count($c);
        $ema = $cls = array_fill(0, $n, null);
        $k = 2 / ($p + 1);
        $count = 0;
        $sum = 0.0;
        $cur = null;
        $last = null;
        $e = null;
        $doneEma = null;
        $doneClose = null;
        for ($i = 0; $i < $n; $i++) {
            $b = intdiv($ts[$i], $htfSec);
            if ($cur !== null && $b !== $cur) { // previous higher-tf candle closed at $last
                $count++;
                if ($count <= $p) {
                    $sum += $last;
                    if ($count === $p) {
                        $e = $sum / $p;
                    }
                } else {
                    $e = $last * $k + $e * (1 - $k);
                }
                $doneEma = $e;
                $doneClose = $last;
            }
            $cur = $b;
            $last = $c[$i];
            $ema[$i] = $doneEma;
            $cls[$i] = $doneClose;
        }
        return [$ema, $cls];
    }

    /** Highest value of the p bars ending at i (inclusive). */
    public static function highest(array $v, int $p): array
    {
        $n = count($v);
        $out = array_fill(0, $n, null);
        for ($i = $p - 1; $i < $n; $i++) {
            $out[$i] = max(array_slice($v, $i - $p + 1, $p));
        }
        return $out;
    }

    /** Lowest value of the p bars ending at i (inclusive). */
    public static function lowest(array $v, int $p): array
    {
        $n = count($v);
        $out = array_fill(0, $n, null);
        for ($i = $p - 1; $i < $n; $i++) {
            $out[$i] = min(array_slice($v, $i - $p + 1, $p));
        }
        return $out;
    }
}
