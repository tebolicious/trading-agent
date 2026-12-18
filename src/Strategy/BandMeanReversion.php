<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * "Mean reversion" from the ACY article: price closes outside the Bollinger Band (20, 2), then closes back inside.
 * Enter on the close back inside. Stop just beyond the recent extreme, target the middle band (the mean).
 * Unlike BollingerReversion there is no ADX gate, and the target is the mean, not a fixed R:R. Only taken when the
 * distance to the mean is at least `min_rr` times the stop (the live risk rules reject anything below 1.5).
 */
final class BandMeanReversion extends Strategy
{
    public static function name(): string
    {
        return 'Band snap-back to the mean';
    }

    public static function describe(): string
    {
        return 'After a close outside the Bollinger Band that closes back inside (optionally with RSI extreme), trade back to the middle band. Stop beyond the recent extreme.';
    }

    public static function defaults(): array
    {
        return ['bb' => 20, 'mult' => 2.0, 'use_rsi' => 0, 'rsi' => 14, 'rsi_lo' => 30, 'rsi_hi' => 70, 'buffer' => 0.2, 'atr' => 14, 'min_rr' => 1.5, 'max_stop' => 3.0, 'rr' => 1.5];
    }

    public static function grid(): array
    {
        return ['mult' => [2.0, 2.5], 'use_rsi' => [0, 1], 'min_rr' => [1.5, 2.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['bb'] + 20;
    }

    public function prepare(array $s): array
    {
        [$mid, $up, $lo] = I::bollinger($s['c'], (int) $this->p['bb'], (float) $this->p['mult']);
        return ['mid' => $mid, 'up' => $up, 'lo' => $lo, 'rsi' => I::rsi($s['c'], (int) $this->p['rsi']), 'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr'])];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        if ($i < 1 || $ind['mid'][$i] === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        return ['bias' => 'range', 'why' => 'mean reversion (no trend filter): trades the snap-back to the middle band'];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($i < 3 || $ind['mid'][$i] === null || $ind['up'][$i - 1] === null || $ind['atr'][$i] === null) {
            return null;
        }
        $a = $ind['atr'][$i];
        $c = $s['c'][$i];
        $pc = $s['c'][$i - 1];
        $rsiPrev = $ind['rsi'][$i - 1];
        $useRsi = (int) $this->p['use_rsi'] === 1;

        if ($pc < $ind['lo'][$i - 1] && $c > $ind['lo'][$i] && (!$useRsi || ($rsiPrev !== null && $rsiPrev < $this->p['rsi_lo']))) {
            $stop = $c - (min($s['l'][$i], $s['l'][$i - 1], $s['l'][$i - 2]) - (float) $this->p['buffer'] * $a);
            $target = $ind['mid'][$i] - $c;
            $side = 'buy';
        } elseif ($pc > $ind['up'][$i - 1] && $c < $ind['up'][$i] && (!$useRsi || ($rsiPrev !== null && $rsiPrev > $this->p['rsi_hi']))) {
            $stop = (max($s['h'][$i], $s['h'][$i - 1], $s['h'][$i - 2]) + (float) $this->p['buffer'] * $a) - $c;
            $target = $c - $ind['mid'][$i];
            $side = 'sell';
        } else {
            return null;
        }
        if ($stop <= 0 || $stop > (float) $this->p['max_stop'] * $a || $target < (float) $this->p['min_rr'] * $stop) {
            return null;
        }
        return ['side' => $side, 'stop_dist' => $stop, 'target_dist' => $target,
                'why' => sprintf('closed back inside the %s band after a close outside; target the middle band (%.1fR)', $side === 'buy' ? 'lower' : 'upper', $target / $stop)];
    }
}
