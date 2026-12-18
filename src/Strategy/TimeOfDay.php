<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Backtester;
use TA\Indicators as I;
use TA\Session;

/**
 * Time-of-day seasonality (Breedon & Ranaldo 2013, "Intraday patterns in FX
 * returns and order flow"): currencies tend to depreciate during their own
 * local trading hours. Also covers gold's documented Asian-hours strength.
 *
 * Fixed-time trade: open at entry_hour London time, close at exit_hour.
 * side = 'buy' | 'sell'. A wide ATR stop protects against shocks.
 */
final class TimeOfDay extends Strategy
{
    public static function name(): string
    {
        return 'Time-of-day seasonality';
    }

    public static function describe(): string
    {
        return 'Research-based (Breedon & Ranaldo 2013): currencies weaken during their home trading hours. Open at a fixed London hour, close at another, wide ATR stop.';
    }

    public static function defaults(): array
    {
        return ['entry_hour' => 8, 'exit_hour' => 13, 'side' => 'sell', 'atr' => 24, 'sl_atr' => 4.0, 'rr' => 20.0, 'weekdays' => 1];
    }

    public static function grid(): array
    {
        return ['entry_hour' => [0, 4, 8, 13, 16, 20], 'exit_hour_offset' => [4, 6, 8], 'side' => ['buy', 'sell']];
    }

    public function __construct(array $params = [])
    {
        if (isset($params['exit_hour_offset'])) {
            $params['exit_hour'] = ((int) ($params['entry_hour'] ?? 8) + (int) $params['exit_hour_offset']) % 24;
        }
        parent::__construct($params);
    }

    public function warmup(): int
    {
        return (int) $this->p['atr'] + 2;
    }

    public function prepare(array $s): array
    {
        $n = count($s['c']);
        $bar = Backtester::barSeconds($s) / 3600;
        $endHour = $day = [];
        for ($i = 0; $i < $n; $i++) {
            [$d, $h] = Session::london($s['ts'][$i]);
            $day[$i] = $d;
            $endHour[$i] = fmod($h + $bar, 24.0); // London hour at which this bar CLOSES
        }
        return ['atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']), 'end' => $endHour, 'day' => $day, 'bar' => $bar];
    }

    public function bias(array $s, array $ind, int $i): array
    {
        return ['bias' => $this->p['side'] === 'buy' ? 'bull' : 'bear', 'why' => sprintf('seasonal window %02d:00-%02d:00 London', $this->p['entry_hour'], $this->p['exit_hour'])];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($ind['atr'][$i] === null || abs($ind['end'][$i] - (float) $this->p['entry_hour']) > 1e-6) {
            return null;
        }
        // London date of the entry moment; skip Saturday/Sunday entries
        $entryTs = $s['ts'][$i] + (int) ($ind['bar'] * 3600);
        $dow = (int) gmdate('N', $entryTs);
        if ($this->p['weekdays'] && $dow >= 6) {
            return null;
        }
        [$d] = Session::london($entryTs);
        $exitDay = (int) $this->p['exit_hour'] > (int) $this->p['entry_hour'] ? $d : $d + 1;
        $exitTs = Session::londonTs($exitDay, (float) $this->p['exit_hour']);
        $stop = (float) $this->p['sl_atr'] * $ind['atr'][$i];
        return $this->levels((string) $this->p['side'], $stop, sprintf('seasonal %s %02d:00-%02d:00 London', strtoupper((string) $this->p['side']), $this->p['entry_hour'], $this->p['exit_hour'])) + ['exit_ts' => $exitTs];
    }
}
