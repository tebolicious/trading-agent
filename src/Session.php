<?php
declare(strict_types=1);

namespace TA;

/**
 * Trading-session helpers in London local time (handles BST/GMT automatically).
 * London opens 08:00 London time = 07:00 UTC in summer, 08:00 UTC in winter.
 */
final class Session
{
    private static array $offsetCache = [];
    private static ?\DateTimeZone $tz = null;

    private static function offset(int $ts): int
    {
        $day = intdiv($ts, 86400);
        if (!isset(self::$offsetCache[$day])) {
            self::$tz ??= new \DateTimeZone('Europe/London');
            // DST switches happen at 01:00 UTC on Sundays (market closed): noon offset is safe.
            self::$offsetCache[$day] = self::$tz->getOffset(new \DateTime('@' . ($day * 86400 + 43200)));
        }
        return self::$offsetCache[$day];
    }

    /** @return array{0:int,1:float} [London day number, London hour as float e.g. 8.25] */
    public static function london(int $ts): array
    {
        $local = $ts + self::offset($ts);
        return [intdiv($local, 86400), ($local % 86400) / 3600];
    }

    /** Unix timestamp of a London local hour on a London day number. */
    public static function londonTs(int $londonDay, float $hour): int
    {
        $approx = (int) ($londonDay * 86400 + $hour * 3600);
        return $approx - self::offset($approx);
    }

    /**
     * Per-bar Asian (pre-London) range state for a candle series.
     *   rhi/rlo  : today's range high/low, set once the range window has ended
     *   hiAfter/loAfter: extremes since the range ended (including bar i)
     *   lh       : London hour of the bar start; day: London day number
     *   avgw     : average range width of the previous 20 days (null if < 10 days known)
     * Only uses bars up to i (causal).
     */
    public static function asianRange(array $s, float $start, float $end): array
    {
        $n = count($s['c']);
        $out = ['rhi' => array_fill(0, $n, null), 'rlo' => array_fill(0, $n, null), 'hiAfter' => array_fill(0, $n, null),
            'loAfter' => array_fill(0, $n, null), 'lh' => [], 'day' => [], 'avgw' => array_fill(0, $n, null)];
        $day = null;
        $hi = -INF;
        $lo = INF;
        $hiA = -INF;
        $loA = INF;
        $widths = [];
        for ($i = 0; $i < $n; $i++) {
            [$d, $h] = self::london($s['ts'][$i]);
            $out['lh'][$i] = $h;
            $out['day'][$i] = $d;
            if ($d !== $day) {
                if ($day !== null && $hi > -INF) {
                    $widths[] = $hi - $lo;
                    if (count($widths) > 20) {
                        array_shift($widths);
                    }
                }
                $day = $d;
                $hi = $hiA = -INF;
                $lo = $loA = INF;
            }
            if ($h >= $start && $h < $end) {
                $hi = max($hi, $s['h'][$i]);
                $lo = min($lo, $s['l'][$i]);
            } elseif ($h >= $end && $hi > -INF) {
                $hiA = max($hiA, $s['h'][$i]);
                $loA = min($loA, $s['l'][$i]);
                $out['rhi'][$i] = $hi;
                $out['rlo'][$i] = $lo;
                $out['hiAfter'][$i] = $hiA;
                $out['loAfter'][$i] = $loA;
                if (count($widths) >= 10) {
                    $out['avgw'][$i] = array_sum($widths) / count($widths);
                }
            }
        }
        return $out;
    }
}
