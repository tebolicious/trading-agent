<?php
declare(strict_types=1);

namespace TA;

use TA\Strategy\Strategy;

/**
 * Bar-by-bar simulation with no look-ahead:
 *  - the signal is read at the CLOSE of bar i
 *  - entry happens at the OPEN of bar i+1, paying the spread
 *  - stop/target are checked against each later bar's high/low; if both are
 *    touched in the same bar we assume the STOP hit first (pessimistic)
 * Results are in R (multiples of the amount risked), so they don't depend on
 * account size.
 */
final class Backtester
{
    /**
     * @param array $s   candle columns from CandleStore::series()
     * @param int   $from first bar index allowed to produce a signal
     * @param ?int  $to   end index (exclusive); null = all
     * @return list<array> trades
     */
    public static function run(Strategy $st, array $s, float $spread, int $from = 0, ?int $to = null, ?array $ind = null): array
    {
        $n = count($s['c']);
        $to = min($to ?? $n, $n);
        $ind ??= $st->prepare($s);
        $start = max($from, $st->warmup());
        $trades = [];
        $pos = null;
        $tfSec = self::barSeconds($s);

        for ($i = $start; $i < $to; $i++) {
            if ($pos !== null && $i >= $pos['entry_i']) {
                $exit = self::checkExit($pos, $s['o'][$i], $s['h'][$i], $s['l'][$i]);
                if ($exit === null && $pos['exit_ts'] !== null && $s['ts'][$i] + $tfSec >= $pos['exit_ts']) {
                    $exit = [$s['c'][$i], 'time']; // time exit at the close of the bar reaching exit_ts
                }
                if ($exit !== null) {
                    $trades[] = self::close($pos, $exit[0], $exit[1], $s['ts'][$i]);
                    $pos = null;
                }
            }
            if ($pos === null && $i + 1 < $to) {
                $sig = $st->signal($s, $ind, $i);
                if ($sig !== null && $sig['stop_dist'] > 0) {
                    $pos = self::open($sig, $s['o'][$i + 1], $spread, $i + 1, $s['ts'][$i + 1]);
                }
            }
        }
        if ($pos !== null) {
            $last = $to - 1;
            $trades[] = self::close($pos, $s['c'][$last], 'end_of_data', $s['ts'][$last]);
        }
        return $trades;
    }

    /** Build a position from a signal: levels anchored on the mid price, entry pays the spread. */
    public static function open(array $sig, float $mid, float $spread, int $entryI = 0, int $ts = 0): array
    {
        $dir = $sig['side'] === 'buy' ? 1 : -1;
        return [
            'side' => $sig['side'],
            'dir' => $dir,
            'entry' => $mid + $dir * $spread,
            'stop' => $mid - $dir * $sig['stop_dist'],
            'target' => $mid + $dir * $sig['target_dist'],
            'entry_i' => $entryI,
            'entry_ts' => $ts,
            'why' => $sig['why'] ?? '',
            'exit_ts' => $sig['exit_ts'] ?? null,
        ];
    }

    /** Bar length in seconds (smallest gap among the first bars). */
    public static function barSeconds(array $s): int
    {
        $min = PHP_INT_MAX;
        for ($k = 1, $m = min(count($s['ts']), 50); $k < $m; $k++) {
            $min = min($min, $s['ts'][$k] - $s['ts'][$k - 1]);
        }
        return $min === PHP_INT_MAX ? 3600 : $min;
    }

    /** @return null|array{0:float,1:string} [exit price, reason] */
    public static function checkExit(array $pos, float $o, float $h, float $l): ?array
    {
        if ($pos['dir'] === 1) {
            if ($o <= $pos['stop']) {
                return [$o, 'stop_gap'];
            }
            if ($l <= $pos['stop']) {
                return [$pos['stop'], 'stop'];
            }
            if ($o >= $pos['target']) {
                return [$o, 'target_gap'];
            }
            if ($h >= $pos['target']) {
                return [$pos['target'], 'target'];
            }
        } else {
            if ($o >= $pos['stop']) {
                return [$o, 'stop_gap'];
            }
            if ($h >= $pos['stop']) {
                return [$pos['stop'], 'stop'];
            }
            if ($o <= $pos['target']) {
                return [$o, 'target_gap'];
            }
            if ($l <= $pos['target']) {
                return [$pos['target'], 'target'];
            }
        }
        return null;
    }

    private static function close(array $pos, float $exit, string $reason, int $ts): array
    {
        $risk = abs($pos['entry'] - $pos['stop']);
        $r = $risk > 0 ? ($exit - $pos['entry']) * $pos['dir'] / $risk : 0.0;
        return [
            'side' => $pos['side'],
            'entry_ts' => $pos['entry_ts'],
            'exit_ts' => $ts,
            'entry' => $pos['entry'],
            'exit' => $exit,
            'stop' => $pos['stop'],
            'target' => $pos['target'],
            'r' => $r,
            'reason' => $reason,
        ];
    }
}
