<?php
declare(strict_types=1);

namespace TA\Strategy;

final class Registry
{
    /** Add new strategy classes here; the optimizer will test them automatically. */
    public const CLASSES = [
        'EmaTrendPullback' => EmaTrendPullback::class,
        'DonchianBreakout' => DonchianBreakout::class,
        'BollingerReversion' => BollingerReversion::class,
        'LondonBreakout' => LondonBreakout::class,
        'AsianRangeFade' => AsianRangeFade::class,
        'DailyMomentum' => DailyMomentum::class,
        'TrendSwingPullback' => TrendSwingPullback::class,
        'LiquiditySweep' => LiquiditySweep::class,
        'RsiDivergence' => RsiDivergence::class,
        'EmaCross' => EmaCross::class,
        'TrendSweepRsi' => TrendSweepRsi::class,
        'TrendBreakoutRetest' => TrendBreakoutRetest::class,
        'TrendSweepHtf' => TrendSweepHtf::class,
        'TimeOfDay' => TimeOfDay::class,
        'FixReversal' => FixReversal::class,
        'SilverBullet' => SilverBullet::class,
    ];

    /** Timeframes each strategy is designed for (others are skipped). */
    public const TIMEFRAMES = [
        'LondonBreakout' => ['15m', '1h'],
        'AsianRangeFade' => ['15m', '1h'],
        'DailyMomentum' => ['1d'],
        'EmaCross' => ['1h'],
        'TrendBreakoutRetest' => ['5m', '15m', '1h'],
        'TrendSweepHtf' => ['5m', '15m', '1h'],
        'TimeOfDay' => ['1h'],
        'FixReversal' => ['1h'],
        'SilverBullet' => ['5m', '15m'],   // on daily candles there are too few crosses to test
    ];

    public static function supports(string $key, string $tf): bool
    {
        return !isset(self::TIMEFRAMES[$key]) || in_array($tf, self::TIMEFRAMES[$key], true);
    }

    public static function make(string $key, array $params = [], ?string $symbol = null): Strategy
    {
        $cls = self::CLASSES[$key] ?? throw new \InvalidArgumentException("Unknown strategy $key");
        $st = new $cls($params);
        $st->symbol = $symbol;
        return $st;
    }

    /** Cartesian product of a strategy's parameter grid. */
    public static function combos(string $key): array
    {
        $cls = self::CLASSES[$key];
        $combos = [[]];
        foreach ($cls::grid() as $param => $values) {
            $next = [];
            foreach ($combos as $c) {
                foreach ($values as $v) {
                    $next[] = $c + [$param => $v];
                }
            }
            $combos = $next;
        }
        return $combos;
    }
}
