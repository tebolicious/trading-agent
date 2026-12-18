<?php
declare(strict_types=1);

namespace TA\Strategy;

use TA\Backtester;
use TA\Indicators as I;
use TA\Market;
use TA\Session;

/**
 * London 4pm fix reversal (Krohn, Mueller & Whelan; Bank of Canada SWP 2021-48;
 * Evans 2018): the US dollar tends to strengthen into the WM/Reuters 4pm London
 * fix and weaken afterwards (V-shape), more strongly at month-end.
 *
 * At 16:00 London: go short USD (buy EURUSD / sell USDJPY ...) and hold `hold` hours.
 *  cond = 1      only if USD actually strengthened over the `pre` hours before the fix
 *  month_end = 1 only on the last trading day of the month
 *  mode = 'momentum': the opposite bet - trade WITH the pre-fix USD move after
 *         the fix (our 2024-2026 data shows continuation, not reversal)
 */
final class FixReversal extends Strategy
{
    public static function name(): string
    {
        return 'London 4pm fix reversal';
    }

    public static function describe(): string
    {
        return 'Research-based (Krohn et al. 2021): the dollar strengthens into the 4pm London fix and weakens after. Short USD at 16:00 London, hold a few hours; optional month-end only.';
    }

    public static function defaults(): array
    {
        return ['mode' => 'reversal', 'hold' => 3, 'pre' => 2, 'cond' => 1, 'month_end' => 0, 'atr' => 24, 'sl_atr' => 4.0, 'rr' => 20.0];
    }

    public static function grid(): array
    {
        return ['hold' => [1, 2, 4], 'pre' => [1, 2, 4], 'cond' => [0, 1], 'month_end' => [0, 1]];
    }

    public function warmup(): int
    {
        return (int) $this->p['atr'] + 5;
    }

    public function prepare(array $s): array
    {
        $n = count($s['c']);
        $bar = Backtester::barSeconds($s);
        $end = $endTs = $day = [];
        for ($i = 0; $i < $n; $i++) {
            $endTs[$i] = $s['ts'][$i] + $bar;
            [$d, $h] = Session::london($endTs[$i]);
            $day[$i] = $d;
            $end[$i] = $h;
        }
        return ['atr' => I::atr($s['h'], $s['l'], $s['c'], (int) $this->p['atr']), 'end' => $end, 'endTs' => $endTs, 'day' => $day];
    }

    /** Last trading day (Mon-Fri) of the month, by London date. */
    public static function isMonthEnd(int $londonDay): bool
    {
        $ts = $londonDay * 86400;
        $next = $ts + 86400;
        while ((int) gmdate('N', $next) >= 6) {
            $next += 86400;
        }
        return gmdate('m', $ts) !== gmdate('m', $next);
    }

    public function bias(array $s, array $ind, int $i): array
    {
        return ['bias' => 'neutral', 'why' => 'waiting for the 16:00 London fix'];
    }

    public function signal(array $s, array $ind, int $i): ?array
    {
        if ($ind['atr'][$i] === null || abs($ind['end'][$i] - 16.0) > 1e-6 || (int) gmdate('N', $ind['endTs'][$i]) >= 6) {
            return null;
        }
        // Which side is "short USD" for this symbol?
        $sym = $this->symbol;
        $usdIsQuote = $sym === null ? true : Market::quote($sym) === 'USD';
        if ($sym !== null && Market::base($sym) !== 'USD' && !$usdIsQuote) {
            return null; // no USD in the pair
        }
        if ($this->p['month_end'] && !self::isMonthEnd($ind['day'][$i])) {
            return null;
        }
        // Pre-fix move: close now vs close `pre` hours earlier (find by timestamp)
        $target = $ind['endTs'][$i] - (int) $this->p['pre'] * 3600;
        $j = $i;
        while ($j > 0 && $ind['endTs'][$j] > $target) {
            $j--;
        }
        if ($ind['endTs'][$j] !== $target) {
            return null; // gap in data
        }
        $pairMove = $s['c'][$i] - $s['c'][$j];
        $usdStronger = $usdIsQuote ? $pairMove < 0 : $pairMove > 0;
        if ($this->p['cond'] && !$usdStronger) {
            return null;
        }
        $side = $usdIsQuote ? 'buy' : 'sell';   // short USD
        if ($this->p['mode'] === 'momentum') {
            if (!$usdStronger && $pairMove == 0.0) {
                return null;
            }
            // trade in the direction of the pre-fix USD move
            $longUsd = $usdStronger;
            $side = ($longUsd xor !$usdIsQuote) ? 'sell' : 'buy';
        }
        $exitTs = $ind['endTs'][$i] + (int) $this->p['hold'] * 3600;
        $stop = (float) $this->p['sl_atr'] * $ind['atr'][$i];
        return $this->levels($side, $stop, sprintf('4pm fix %s: USD %s over the %dh before the fix%s; %s for %dh',
            $this->p['mode'], $usdStronger ? 'strengthened' : 'weakened', $this->p['pre'], $this->p['month_end'] ? ' (month-end)' : '',
            $this->p['mode'] === 'momentum' ? 'follow the USD move' : 'short USD', $this->p['hold'])) + ['exit_ts' => $exitTs];
    }
}
