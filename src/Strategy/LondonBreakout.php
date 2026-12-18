<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Session;

/**
 * London open breakout.
 * Identify: during the Asian session (00:00 to range_end London time) the market
 *           builds a range while volume is low.
 * Predict:  when London opens, big money enters. The FIRST candle that closes
 *           outside the Asian range shows the direction of the day.
 * Stop:     inside the range (stop_frac of the range width back from the break level).
 * Exit:     target (rr x risk), stop, or time exit at exit_hour London time.
 * Filter:   skip days whose Asian range is unusually wide (no compression).
 */
final class LondonBreakout extends Strategy
{
    public static function name(): string
    {
        return 'London open breakout';
    }

    public static function describe(): string
    {
        return 'Mark the Asian session range; trade the first close outside it after the London open. Stop inside the range, target R:R or time exit in the afternoon.';
    }

    public static function defaults(): array
    {
        return ['range_start' => 0, 'range_end' => 8, 'entry_end' => 11, 'exit_hour' => 16, 'stop_frac' => 0.5, 'range_max' => 1.5, 'rr' => 2.0];
    }

    public static function grid(): array
    {
        return [
            'range_end' => [7, 8],
            'entry_end' => [10, 12],
            'exit_hour' => [16, 20],
            'stop_frac' => [0.5, 1.0],
            'range_max' => [1.0, 9.0],   // 9 = effectively no filter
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
        // first close outside the range today (only the first breakout of the day counts)
        $n = count($s['c']);
        $r['first'] = array_fill(0, $n, false);
        $broken = [];
        for ($i = 0; $i < $n; $i++) {
            if ($r['rhi'][$i] === null) {
                continue;
            }
            $d = $r['day'][$i];
            if (empty($broken[$d]) && ($s['c'][$i] > $r['rhi'][$i] || $s['c'][$i] < $r['rlo'][$i])) {
                $r['first'][$i] = true;
                $broken[$d] = true;
            }
        }
        return $r;
    }

    public function bias(array $s, array $ind, int $i): array
    {
        if ($ind['rhi'][$i] === null) {
            return ['bias' => 'neutral', 'why' => sprintf('building Asian range (London %05.2f)', $ind['lh'][$i])];
        }
        $c = $s['c'][$i];
        $pos = $c > $ind['rhi'][$i] ? 'above' : ($c < $ind['rlo'][$i] ? 'below' : 'inside');
        return ['bias' => $pos === 'above' ? 'bull' : ($pos === 'below' ? 'bear' : 'neutral'),
            'why' => sprintf('Asian range %s-%s, price %s', self::fmt($ind['rlo'][$i]), self::fmt($ind['rhi'][$i]), $pos)];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if (!$ind['first'][$i] || $ind['lh'][$i] >= $this->p['entry_end']) {
            return null;
        }
        $hi = $ind['rhi'][$i];
        $lo = $ind['rlo'][$i];
        $w = $hi - $lo;
        if ($w <= 0) {
            return null;
        }
        if ($ind['avgw'][$i] === null) {
            return null;
        }
        if ($w > $ind['avgw'][$i] * $this->p['range_max']) {
            return null; // range too wide: no compression, move already happened
        }
        $c = $s['c'][$i];
        $exitTs = Session::londonTs($ind['day'][$i], (float) $this->p['exit_hour']);
        $frac = (float) $this->p['stop_frac'];
        if ($c > $hi) {
            $stop = $c - ($hi - $frac * $w);
            $sig = $this->levels('buy', $stop, sprintf('first close above Asian range high %s (range %.0f%% of avg)', self::fmt($hi), 100 * $w / $ind['avgw'][$i]));
        } else {
            $stop = ($lo + $frac * $w) - $c;
            $sig = $this->levels('sell', $stop, sprintf('first close below Asian range low %s (range %.0f%% of avg)', self::fmt($lo), 100 * $w / $ind['avgw'][$i]));
        }
        return $sig + ['exit_ts' => $exitTs];
    }
}
