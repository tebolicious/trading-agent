<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * Trend-following pullback ("buy the dip in an uptrend").
 * Identify: EMAs stacked (fast > slow > trend) = uptrend; reverse = downtrend.
 * Predict:  price pulls back to the fast EMA and the bar closes back in the
 *           trend direction with RSI in a healthy zone -> trend resumes.
 */
final class EmaTrendPullback extends Strategy
{
    public static function name(): string
    {
        return 'EMA trend pullback';
    }

    public static function describe(): string
    {
        return 'Trade with the trend: when the EMAs are stacked, buy pullbacks to the fast EMA (sell rallies in a downtrend). Stop = ATR multiple, target = R:R multiple.';
    }

    public static function defaults(): array
    {
        return ['fast' => 20, 'slow' => 50, 'trend' => 200, 'rsi' => 14, 'atr' => 14, 'sl_atr' => 1.5, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['fast' => [10, 20], 'trend' => [100, 200], 'sl_atr' => [1.0, 1.5, 2.0], 'rr' => [1.5, 2.0, 3.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['trend'] + 5;
    }

    public function prepare(array $s): array
    {
        return [
            'ef' => I::ema($s['c'], (int) $this->p['fast']),
            'es' => I::ema($s['c'], (int) $this->p['slow']),
            'et' => I::ema($s['c'], (int) $this->p['trend']),
            'rsi' => I::rsi($s['c'], (int) $this->p['rsi']),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
        ];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        [$f, $sl, $t, $c] = [$ind['ef'][$i], $ind['es'][$i], $ind['et'][$i], $s['c'][$i]];
        if ($t === null || $sl === null || $f === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        if ($f > $sl && $sl > $t && $c > $t) {
            return ['bias' => 'bull', 'why' => sprintf('uptrend: EMA%d > EMA%d > EMA%d', $this->p['fast'], $this->p['slow'], $this->p['trend'])];
        }
        if ($f < $sl && $sl < $t && $c < $t) {
            return ['bias' => 'bear', 'why' => sprintf('downtrend: EMA%d < EMA%d < EMA%d', $this->p['fast'], $this->p['slow'], $this->p['trend'])];
        }
        return ['bias' => 'neutral', 'why' => 'EMAs not stacked (no clean trend)'];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        $atr = $ind['atr'][$i];
        $rsi = $ind['rsi'][$i];
        $ef = $ind['ef'][$i];
        if ($atr === null || $rsi === null || $ef === null) {
            return null;
        }
        $b = $this->bias($s, $ind, $i)['bias'];
        [$o, $h, $l, $c] = [$s['o'][$i], $s['h'][$i], $s['l'][$i], $s['c'][$i]];
        $stop = (float) $this->p['sl_atr'] * $atr;

        if ($b === 'bull' && $l <= $ef && $c > $ef && $c > $o && $rsi >= 40 && $rsi <= 65) {
            return $this->levels('buy', $stop, sprintf('uptrend pullback touched EMA%d (%s) and closed bullish above it, RSI %.1f', $this->p['fast'], self::fmt($ef), $rsi));
        }
        if ($b === 'bear' && $h >= $ef && $c < $ef && $c < $o && $rsi <= 60 && $rsi >= 35) {
            return $this->levels('sell', $stop, sprintf('downtrend rally touched EMA%d (%s) and closed bearish below it, RSI %.1f', $this->p['fast'], self::fmt($ef), $rsi));
        }
        return null;
    }
}
