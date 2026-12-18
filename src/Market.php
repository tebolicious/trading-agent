<?php
declare(strict_types=1);

namespace TA;

/** Facts about FX symbols and timeframes. Symbols are 6 letters, e.g. GBPUSD or XAUUSD (gold). */
final class Market
{
    public const TF_SECONDS = ['5m' => 300, '15m' => 900, '1h' => 3600, '1d' => 86400];

    public static function tfSeconds(string $tf): int
    {
        if (!isset(self::TF_SECONDS[$tf])) {
            throw new \InvalidArgumentException("Unsupported timeframe $tf (use 5m, 15m, 1h or 1d)");
        }
        return self::TF_SECONDS[$tf];
    }

    public static function base(string $symbol): string
    {
        return substr($symbol, 0, 3);
    }

    public static function quote(string $symbol): string
    {
        return substr($symbol, 3, 3);
    }

    public static function isGold(string $symbol): bool
    {
        return self::base($symbol) === 'XAU';
    }

    /** 1 pip: 0.01 for JPY pairs, 0.10 USD for gold, 0.0001 otherwise. */
    public static function pip(string $symbol): float
    {
        if (self::isGold($symbol)) {
            return 0.1;
        }
        return self::quote($symbol) === 'JPY' ? 0.01 : 0.0001;
    }

    public static function decimals(string $symbol): int
    {
        if (self::isGold($symbol)) {
            return 2;
        }
        return self::quote($symbol) === 'JPY' ? 3 : 5;
    }

    /** Smallest position step: gold trades in 0.01 oz, FX in whole units. */
    public static function unitStep(string $symbol): float
    {
        return self::isGold($symbol) ? 0.01 : 1.0;
    }

    /** Assumed round-trip cost in price units. Gold has its own (typical retail ~0.30 USD/oz). */
    public static function spread(string $symbol): float
    {
        if (self::isGold($symbol)) {
            return 3 * Settings::float('spread_pips') / 1.5 * self::pip($symbol); // 0.30 at the default 1.5
        }
        return Settings::float('spread_pips') * self::pip($symbol);
    }

    /** Spot FX trades Sunday ~21:00 UTC to Friday ~21:00 UTC. */
    public static function isOpen(?int $ts = null): bool
    {
        $ts ??= time();
        $dow = (int) gmdate('w', $ts); // 0 = Sunday
        $hour = (int) gmdate('G', $ts);
        if ($dow === 6) {
            return false;
        }
        if ($dow === 5 && $hour >= 21) {
            return false;
        }
        if ($dow === 0 && $hour < 21) {
            return false;
        }
        return true;
    }

    /**
     * How many USD one unit of `$currency` is worth, using the latest stored
     * candles (e.g. JPY -> 1 / USDJPY). Needed to size positions and convert P&L.
     */
    public static function usdPer(string $currency): float
    {
        if ($currency === 'USD') {
            return 1.0;
        }
        foreach (["{$currency}USD" => false, "USD{$currency}" => true] as $sym => $invert) {
            $px = CandleStore::lastClose($sym);
            if ($px) {
                return $invert ? 1 / $px : $px;
            }
        }
        // Not in the watchlist: fetch a daily candle once.
        $sym = "{$currency}USD";
        CandleStore::sync($sym, '1d');
        $px = CandleStore::lastClose($sym);
        if (!$px) {
            throw new \RuntimeException("No USD conversion rate for $currency");
        }
        return $px;
    }
}
