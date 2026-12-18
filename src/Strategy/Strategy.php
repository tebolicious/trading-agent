<?php
declare(strict_types=1);

namespace TA\Strategy;

/**
 * A rule-based strategy. The same code runs in backtests and live, so what is
 * tested is exactly what trades.
 *
 *  - prepare(): compute indicators once over a candle series
 *  - bias():    IDENTIFY  - what is the market doing? (bull / bear / range)
 *  - signal():  PREDICT   - is there a setup at the close of bar $i? If so give
 *               side, stop distance and target distance (in price units).
 */
abstract class Strategy
{
    public array $p;

    /** Market being traded (some strategies depend on it, e.g. which side is "short USD"). */
    public ?string $symbol = null;

    public function __construct(array $params = [])
    {
        $this->p = array_merge(static::defaults(), $params);
    }

    abstract public static function name(): string;

    abstract public static function describe(): string;

    abstract public static function defaults(): array;

    /** Parameter values the optimizer is allowed to try. */
    abstract public static function grid(): array;

    /** Bars needed before indicators are valid. */
    abstract public function warmup(): int;

    abstract public function prepare(array $s): array;

    /** @return array{bias:string, why:string} */
    abstract public function bias(array $s, array $ind, int $i): array;

    /** @return null|array{side:string, stop_dist:float, target_dist:float, why:string, exit_ts?:int} */
    abstract public function signal(array $s, array $ind, int $i): ?array;

    protected function levels(string $side, float $stopDist, string $why): array
    {
        return [
            'side' => $side,
            'stop_dist' => $stopDist,
            'target_dist' => $stopDist * (float) $this->p['rr'],
            'why' => $why,
        ];
    }

    protected static function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 5, '.', ''), '0'), '.');
    }
}
