<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Indicators as I;

/**
 * Our own combination: the London open breakout (the one idea that showed a small, steady edge) taken ONLY when it
 * agrees with the daily trend. The daily trend is the last completed daily close against its EMA, and that EMA must
 * be sloping the same way. Breakouts against the daily trend are skipped.
 *
 * Designed before looking at results, with one tunable number (the daily EMA length) so there is little to overfit.
 * Entry, stop, target and time exit are exactly LondonBreakout's (its live parameters are the defaults).
 */
final class TrendLondonBreakout extends Strategy
{
    private LondonBreakout $base;

    public function __construct(array $params = [])
    {
        parent::__construct($params);
        $this->base = new LondonBreakout(array_intersect_key($this->p, LondonBreakout::defaults()));
    }

    public static function name(): string
    {
        return 'Trend-aligned London breakout';
    }

    public static function describe(): string
    {
        return 'London open breakout of the Asian range, taken only in the direction of the daily trend (daily close vs a rising/falling daily EMA). Same stop, target and time exit as the plain London breakout.';
    }

    public static function defaults(): array
    {
        return ['range_start' => 0, 'range_end' => 7, 'entry_end' => 10, 'exit_hour' => 16, 'stop_frac' => 1.0, 'range_max' => 1.0, 'rr' => 3.0,
                'htf_ema' => 50, 'slope_days' => 5];
    }

    public static function grid(): array
    {
        return ['htf_ema' => [20, 50]];
    }

    public function warmup(): int
    {
        return 24 * ((int) $this->p['htf_ema'] + (int) $this->p['slope_days'] + 2);
    }

    public function prepare(array $s): array
    {
        $ind = $this->base->prepare($s);
        [$he, $hc] = I::htfEma($s['ts'], $s['c'], 86400, (int) $this->p['htf_ema']);
        // EMA value `slope_days` daily candles ago = value 24h*slope_days bars earlier on hourly data; use timestamps to stay timeframe-agnostic
        $n = count($s['c']);
        $lagSec = (int) $this->p['slope_days'] * 86400;
        $slope = array_fill(0, $n, null);
        $j = 0;
        for ($i = 0; $i < $n; $i++) {
            while ($j < $i && $s['ts'][$j] < $s['ts'][$i] - $lagSec) { $j++; }
            if ($he[$i] !== null && $he[$j] !== null && $s['ts'][$j] <= $s['ts'][$i] - $lagSec + 86400) {
                $slope[$i] = $he[$i] - $he[$j];
            }
        }
        $ind['he'] = $he; $ind['hc'] = $hc; $ind['slope'] = $slope;
        return $ind;
    }

    private function dailyTrend(array $ind, int $i): ?string
    {
        if ($ind['he'][$i] === null || $ind['slope'][$i] === null) {
            return null;
        }
        if ($ind['hc'][$i] > $ind['he'][$i] && $ind['slope'][$i] > 0) { return 'bull'; }
        if ($ind['hc'][$i] < $ind['he'][$i] && $ind['slope'][$i] < 0) { return 'bear'; }
        return 'flat';
    }

    public function bias(array $s, array $ind, int $i): array
    {
        $t = $this->dailyTrend($ind, $i);
        $b = $this->base->bias($s, $ind, $i);
        return ['bias' => $b['bias'], 'why' => $b['why'] . '; daily trend: ' . ($t ?? 'n/a')];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        $sig = $this->base->signal($s, $ind, $i);
        if ($sig === null) {
            return null;
        }
        $t = $this->dailyTrend($ind, $i);
        if (($sig['side'] === 'buy' && $t !== 'bull') || ($sig['side'] === 'sell' && $t !== 'bear')) {
            return null;
        }
        $sig['why'] .= sprintf(', with the daily trend (%s, EMA%d)', $t, $this->p['htf_ema']);
        return $sig;
    }
}
