<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * Breakout: when price closes above the highest high of the last N bars while
 * trend strength (ADX) is rising, demand is overwhelming supply -> momentum.
 */
final class DonchianBreakout extends Strategy
{
    public static function name(): string
    {
        return 'Donchian breakout';
    }

    public static function describe(): string
    {
        return 'Buy a fresh close above the N-bar high (sell below the N-bar low) in the direction of the long-term EMA, only when ADX shows a strong trend.';
    }

    public static function defaults(): array
    {
        return ['n' => 20, 'trend' => 100, 'adx' => 14, 'adx_min' => 20, 'atr' => 14, 'sl_atr' => 2.0, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return ['n' => [20, 55], 'adx_min' => [15, 20, 25], 'sl_atr' => [1.5, 2.0, 3.0], 'rr' => [1.5, 2.0, 3.0]];
    }

    public function warmup(): int
    {
        return max((int) $this->p['trend'], (int) $this->p['n'], 2 * (int) $this->p['adx']) + 5;
    }

    public function prepare(array $s): array
    {
        $n = (int) $this->p['n'];
        return [
            'hh' => I::highest($s['h'], $n),
            'll' => I::lowest($s['l'], $n),
            'et' => I::ema($s['c'], (int) $this->p['trend']),
            'adx' => I::adx($s['h'], $s['l'], $s['c'], (int) $this->p['adx']),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
        ];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        $et = $ind['et'][$i];
        $adx = $ind['adx'][$i];
        if ($et === null || $adx === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        $strength = $adx >= $this->p['adx_min'] ? 'trending' : 'weak trend';
        $dir = $s['c'][$i] > $et ? 'bull' : 'bear';
        return ['bias' => $adx >= $this->p['adx_min'] ? $dir : 'neutral', 'why' => sprintf('price %s EMA%d, ADX %.1f (%s)', $dir === 'bull' ? 'above' : 'below', $this->p['trend'], $adx, $strength)];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($i < 2) {
            return null;
        }
        $hhPrev = $ind['hh'][$i - 1];
        $llPrev = $ind['ll'][$i - 1];
        $hhPrev2 = $ind['hh'][$i - 2];
        $llPrev2 = $ind['ll'][$i - 2];
        $atr = $ind['atr'][$i];
        $adx = $ind['adx'][$i];
        $et = $ind['et'][$i];
        if ($hhPrev2 === null || $atr === null || $adx === null || $et === null || $adx < $this->p['adx_min']) {
            return null;
        }
        $c = $s['c'][$i];
        $cPrev = $s['c'][$i - 1];
        $stop = (float) $this->p['sl_atr'] * $atr;
        if ($c > $hhPrev && $cPrev <= $hhPrev2 && $c > $et) {
            return $this->levels('buy', $stop, sprintf('closed above %d-bar high %s, ADX %.1f, above EMA%d', $this->p['n'], self::fmt($hhPrev), $adx, $this->p['trend']));
        }
        if ($c < $llPrev && $cPrev >= $llPrev2 && $c < $et) {
            return $this->levels('sell', $stop, sprintf('closed below %d-bar low %s, ADX %.1f, below EMA%d', $this->p['n'], self::fmt($llPrev), $adx, $this->p['trend']));
        }
        return null;
    }
}
