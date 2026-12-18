<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * Mean reversion in ranging markets: when there is no trend (low ADX) and price
 * is stretched outside the Bollinger Band with RSI oversold/overbought, then
 * snaps back inside the band, expect a move back toward the middle.
 */
final class BollingerReversion extends Strategy
{
    public static function name(): string
    {
        return 'Bollinger range reversion';
    }

    public static function describe(): string
    {
        return 'Only in ranging markets (low ADX): buy when price re-enters the lower Bollinger Band after an RSI-oversold close (sell at the upper band when overbought).';
    }

    public static function defaults(): array
    {
        return ['bb' => 20, 'mult' => 2.0, 'rsi' => 14, 'rsi_lo' => 30, 'rsi_hi' => 70, 'adx' => 14, 'adx_max' => 20, 'atr' => 14, 'sl_atr' => 1.5, 'rr' => 1.5];
    }

    public static function grid(): array
    {
        return ['mult' => [2.0, 2.5], 'adx_max' => [20, 25], 'sl_atr' => [1.0, 1.5, 2.0], 'rr' => [1.0, 1.5, 2.0]];
    }

    public function warmup(): int
    {
        return max((int) $this->p['bb'], 2 * (int) $this->p['adx']) + 5;
    }

    public function prepare(array $s): array
    {
        [$mid, $up, $lo] = I::bollinger($s['c'], (int) $this->p['bb'], (float) $this->p['mult']);
        return [
            'mid' => $mid, 'up' => $up, 'lo' => $lo,
            'rsi' => I::rsi($s['c'], (int) $this->p['rsi']),
            'adx' => I::adx($s['h'], $s['l'], $s['c'], (int) $this->p['adx']),
            'atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']),
        ];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        $adx = $ind['adx'][$i];
        if ($adx === null) {
            return ['bias' => 'neutral', 'why' => 'not enough data'];
        }
        return $adx < $this->p['adx_max']
            ? ['bias' => 'range', 'why' => sprintf('ranging market, ADX %.1f < %d', $adx, $this->p['adx_max'])]
            : ['bias' => 'neutral', 'why' => sprintf('trending (ADX %.1f), reversion disabled', $adx)];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($i < 1) {
            return null;
        }
        $adx = $ind['adx'][$i];
        $atr = $ind['atr'][$i];
        $rsiPrev = $ind['rsi'][$i - 1];
        $loPrev = $ind['lo'][$i - 1];
        $upPrev = $ind['up'][$i - 1];
        if ($adx === null || $atr === null || $rsiPrev === null || $loPrev === null || $adx >= $this->p['adx_max']) {
            return null;
        }
        $c = $s['c'][$i];
        $cPrev = $s['c'][$i - 1];
        $stop = (float) $this->p['sl_atr'] * $atr;
        if ($cPrev < $loPrev && $c > $ind['lo'][$i] && $rsiPrev < $this->p['rsi_lo']) {
            return $this->levels('buy', $stop, sprintf('range: closed back inside lower band after RSI %.1f oversold, ADX %.1f', $rsiPrev, $adx));
        }
        if ($cPrev > $upPrev && $c < $ind['up'][$i] && $rsiPrev > $this->p['rsi_hi']) {
            return $this->levels('sell', $stop, sprintf('range: closed back inside upper band after RSI %.1f overbought, ADX %.1f', $rsiPrev, $adx));
        }
        return null;
    }
}
