<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * "Trend following" from the ACY article: a 200 EMA with a clear slope gives the bias; wait for a pullback of the
 * last impulse leg into the 38.2%-61.8% Fibonacci zone, near the EMA, and enter on a reversal candle (hammer or
 * engulfing). Stop beyond the pullback swing, target = R:R (the article asks for at least 1:2).
 */
final class FibTrendPullback extends Strategy
{
    public static function name(): string
    {
        return 'Fib trend pullback';
    }

    public static function describe(): string
    {
        return 'Trade with a sloping 200 EMA: buy a 38.2-61.8% Fibonacci pullback of the last impulse leg when a hammer/engulfing candle forms near the EMA (sell the mirror image). Stop beyond the pullback swing, target R:R.';
    }

    public static function defaults(): array
    {
        return ['ema' => 200, 'slope_n' => 20, 'slope_atr' => 1.0, 'swing' => 30, 'min_leg' => 2.0, 'fib_lo' => 0.382, 'fib_hi' => 0.618,
                'ema_tol' => 99.0, 'buffer' => 0.2, 'max_stop' => 4.0, 'atr' => 14, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['ema' => [100, 200], 'fib_hi' => [0.5, 0.618], 'ema_tol' => [2.0, 99.0], 'rr' => [2.0, 3.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['ema'] + (int) $this->p['slope_n'] + 2 * (int) $this->p['swing'];
    }

    public function prepare(array $s): array
    {
        return [
            'ema' => I::ema($s['c'], (int) $this->p['ema']),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
        ];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        $n = (int) $this->p['slope_n'];
        $e = $ind['ema'][$i] ?? null;
        $e0 = $ind['ema'][$i - $n] ?? null;
        $a = $ind['atr'][$i] ?? null;
        if ($e === null || $e0 === null || $a === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        $rise = ($e - $e0) / $a;
        $c = $s['c'][$i];
        if ($c > $e && $rise >= (float) $this->p['slope_atr']) {
            return ['bias' => 'bull', 'why' => sprintf('price above a rising EMA%d (+%.1f ATR over %d bars)', $this->p['ema'], $rise, $n)];
        }
        if ($c < $e && $rise <= -(float) $this->p['slope_atr']) {
            return ['bias' => 'bear', 'why' => sprintf('price below a falling EMA%d (%.1f ATR over %d bars)', $this->p['ema'], $rise, $n)];
        }
        return ['bias' => 'neutral', 'why' => sprintf('EMA%d is flat or price is on the wrong side (slope %.1f ATR)', $this->p['ema'], $rise)];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        $b = $this->bias($s, $ind, $i)['bias'];
        if ($b === 'neutral' || $i < 3) {
            return null;
        }
        $a = $ind['atr'][$i];
        $e = $ind['ema'][$i];
        $sw = (int) $this->p['swing'];
        $o = $s['o'][$i]; $h = $s['h'][$i]; $l = $s['l'][$i]; $c = $s['c'][$i];
        $po = $s['o'][$i - 1]; $pc = $s['c'][$i - 1];
        $rng = max($h - $l, 1e-12);
        $body = abs($c - $o);
        $from = max(0, $i - $sw);

        if ($b === 'bull') {
            // impulse leg: lowest low before the highest high of the window, high must be behind us (pullback under way)
            $hi = $from;
            for ($j = $from; $j < $i; $j++) {
                if ($s['h'][$j] >= $s['h'][$hi]) { $hi = $j; }
            }
            if ($hi >= $i - 1) { return null; }
            $lo = max(0, $hi - $sw);
            $leg0 = $s['l'][$lo];
            for ($j = $lo; $j <= $hi; $j++) { $leg0 = min($leg0, $s['l'][$j]); }
            $leg = $s['h'][$hi] - $leg0;
            if ($leg < (float) $this->p['min_leg'] * $a) { return null; }
            $retr = ($s['h'][$hi] - $l) / $leg;
            if ($retr < (float) $this->p['fib_lo'] || $retr > (float) $this->p['fib_hi']) { return null; }
            if ($l > $e + (float) $this->p['ema_tol'] * $a) { return null; }   // not near the EMA
            $hammer = ($o - $l) >= 2 * max($body, 1e-12) && ($c - $l) / $rng >= 0.6 && $c > $o;
            $engulf = $pc < $po && $c > $o && $c >= $po && $o <= $pc;
            if (!$hammer && !$engulf) { return null; }
            $swingLow = min($l, $s['l'][$i - 1], $s['l'][$i - 2]);
            $stop = $c - ($swingLow - (float) $this->p['buffer'] * $a);
            if ($stop <= 0 || $stop > (float) $this->p['max_stop'] * $a) { return null; }
            return $this->levels('buy', $stop, sprintf('%s after a %.0f%% pullback of the last leg, %s', $hammer ? 'hammer' : 'bullish engulfing', $retr * 100, $this->bias($s, $ind, $i)['why']));
        }

        $lo = $from;
        for ($j = $from; $j < $i; $j++) {
            if ($s['l'][$j] <= $s['l'][$lo]) { $lo = $j; }
        }
        if ($lo >= $i - 1) { return null; }
        $hi0 = max(0, $lo - $sw);
        $leg0 = $s['h'][$hi0];
        for ($j = $hi0; $j <= $lo; $j++) { $leg0 = max($leg0, $s['h'][$j]); }
        $leg = $leg0 - $s['l'][$lo];
        if ($leg < (float) $this->p['min_leg'] * $a) { return null; }
        $retr = ($h - $s['l'][$lo]) / $leg;
        if ($retr < (float) $this->p['fib_lo'] || $retr > (float) $this->p['fib_hi']) { return null; }
        if ($h < $e - (float) $this->p['ema_tol'] * $a) { return null; }
        $star = ($h - $o) >= 2 * max($body, 1e-12) && ($h - $c) / $rng >= 0.6 && $c < $o;
        $engulf = $pc > $po && $c < $o && $c <= $po && $o >= $pc;
        if (!$star && !$engulf) { return null; }
        $swingHigh = max($h, $s['h'][$i - 1], $s['h'][$i - 2]);
        $stop = ($swingHigh + (float) $this->p['buffer'] * $a) - $c;
        if ($stop <= 0 || $stop > (float) $this->p['max_stop'] * $a) { return null; }
        return $this->levels('sell', $stop, sprintf('%s after a %.0f%% pullback of the last leg, %s', $star ? 'shooting star' : 'bearish engulfing', $retr * 100, $this->bias($s, $ind, $i)['why']));
    }
}
