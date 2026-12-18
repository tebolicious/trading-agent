<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Session;

/**
 * False-breakout fade (stop hunt).
 * Identify: the Asian session range.
 * Predict:  after the open, price pokes beyond the range (taking out stops) and
 *           then CLOSES back inside: the breakout failed, so price is likely to
 *           travel back through the range.
 * Stop:     just beyond the extreme of the failed breakout.
 */
final class AsianRangeFade extends Strategy
{
    public static function name(): string
    {
        return 'Asian range false-breakout fade';
    }

    public static function describe(): string
    {
        return 'When London pokes outside the Asian range and closes back inside, trade back into the range. Stop beyond the failed breakout extreme.';
    }

    public static function defaults(): array
    {
        return ['range_start' => 0, 'range_end' => 8, 'entry_end' => 12, 'exit_hour' => 16, 'buffer' => 0.1, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return [
            'range_end' => [7, 8],
            'entry_end' => [11, 14],
            'exit_hour' => [16, 20],
            'buffer' => [0.0, 0.25],
            'rr' => [1.5, 2.0, 3.0],
        ];
    }

    public function warmup(): int
    {
        return 50;
    }

    public function prepare(array $s): array
    {
        $r = Session::asianRange($s, (float) $this->p['range_start'], (float) $this->p['range_end']);
        $n = count($s['c']);
        $r['fade'] = array_fill(0, $n, null); // 'buy' | 'sell' on the first failed breakout of the day
        $done = [];
        for ($i = 0; $i < $n; $i++) {
            if ($r['rhi'][$i] === null) {
                continue;
            }
            $d = $r['day'][$i];
            if (!empty($done[$d])) {
                continue;
            }
            $c = $s['c'][$i];
            if ($r['hiAfter'][$i] > $r['rhi'][$i] && $c < $r['rhi'][$i] && $c > $r['rlo'][$i]) {
                $r['fade'][$i] = 'sell';
                $done[$d] = true;
            } elseif ($r['loAfter'][$i] < $r['rlo'][$i] && $c > $r['rlo'][$i] && $c < $r['rhi'][$i]) {
                $r['fade'][$i] = 'buy';
                $done[$d] = true;
            } elseif ($c > $r['rhi'][$i] || $c < $r['rlo'][$i]) {
                continue; // currently breaking out; wait to see if it fails
            }
        }
        return $r;
    }

    public function bias(array $s, array $ind, int $i): array
    {
        if ($ind['rhi'][$i] === null) {
            return ['bias' => 'neutral', 'why' => 'building Asian range'];
        }
        return ['bias' => 'range', 'why' => sprintf('Asian range %s-%s, high since open %s, low since open %s',
            self::fmt($ind['rlo'][$i]), self::fmt($ind['rhi'][$i]), self::fmt($ind['hiAfter'][$i]), self::fmt($ind['loAfter'][$i]))];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        $side = $ind['fade'][$i];
        if ($side === null || $ind['lh'][$i] >= $this->p['entry_end']) {
            return null;
        }
        $w = $ind['rhi'][$i] - $ind['rlo'][$i];
        if ($w <= 0) {
            return null;
        }
        $c = $s['c'][$i];
        $buf = (float) $this->p['buffer'] * $w;
        $exitTs = Session::londonTs($ind['day'][$i], (float) $this->p['exit_hour']);
        if ($side === 'sell') {
            $sig = $this->levels('sell', $ind['hiAfter'][$i] + $buf - $c, sprintf('failed breakout above Asian high %s (spiked to %s), closed back inside', self::fmt($ind['rhi'][$i]), self::fmt($ind['hiAfter'][$i])));
        } else {
            $sig = $this->levels('buy', $c - ($ind['loAfter'][$i] - $buf), sprintf('failed breakout below Asian low %s (spiked to %s), closed back inside', self::fmt($ind['rlo'][$i]), self::fmt($ind['loAfter'][$i])));
        }
        return $sig['stop_dist'] > 0 ? $sig + ['exit_ts' => $exitTs] : null;
    }
}
