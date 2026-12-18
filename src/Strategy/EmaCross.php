<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/** Moving-average crossover: buy when the fast EMA crosses above the slow EMA, sell on the opposite. */
final class EmaCross extends Strategy
{
    public static function name(): string
    {
        return 'EMA crossover (50/200)';
    }

    public static function describe(): string
    {
        return 'Buy when the fast EMA crosses above the slow EMA (golden cross), sell when it crosses below. ATR stop, R:R target.';
    }

    public static function defaults(): array
    {
        return ['fast' => 50, 'slow' => 200, 'atr' => 14, 'sl_atr' => 3.0, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['fast' => [20, 50], 'slow' => [100, 200], 'sl_atr' => [2.0, 3.0], 'rr' => [2.0, 3.0, 5.0]];
    }

    public function warmup(): int
    {
        return (int) $this->p['slow'] + 5;
    }

    public function prepare(array $s): array
    {
        return [
            'f' => I::ema($s['c'], (int) $this->p['fast']),
            's' => I::ema($s['c'], (int) $this->p['slow']),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
        ];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        if ($ind['s'][$i] === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        $up = $ind['f'][$i] > $ind['s'][$i];
        return ['bias' => $up ? 'bull' : 'bear', 'why' => sprintf('EMA%d %s EMA%d', $this->p['fast'], $up ? 'above' : 'below', $this->p['slow'])];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($i < 1 || $ind['s'][$i - 1] === null || $ind['atr'][$i] === null) {
            return null;
        }
        $prev = $ind['f'][$i - 1] - $ind['s'][$i - 1];
        $now = $ind['f'][$i] - $ind['s'][$i];
        $stop = (float) $this->p['sl_atr'] * $ind['atr'][$i];
        if ($prev <= 0 && $now > 0) {
            return $this->levels('buy', $stop, sprintf('golden cross: EMA%d crossed above EMA%d', $this->p['fast'], $this->p['slow']));
        }
        if ($prev >= 0 && $now < 0) {
            return $this->levels('sell', $stop, sprintf('death cross: EMA%d crossed below EMA%d', $this->p['fast'], $this->p['slow']));
        }
        return null;
    }
}
