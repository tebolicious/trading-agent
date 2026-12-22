<?php
declare(strict_types=1);

namespace TA;

/**
 * Runtime settings editable from the dashboard. These are the "Game Plan" and
 * "Discipline" rules: the agent cannot break them.
 */
final class Settings
{
    public const DEFAULTS = [
        'trading_enabled'        => '1',      // master kill switch
        'mode'                   => 'paper',  // paper | exness (Exness Trader API) | mt5 (EA bridge) | oanda
        'watchlist'              => 'EURUSD,GBPUSD,USDJPY,AUDUSD',
        'timeframes'             => '1h,15m',
        'starting_balance'       => '1000',   // paper account, USD
        'risk_per_trade_pct'     => '1',      // % of balance risked per trade
        'dynamic_risk'           => '0',      // 1 = size each trade between risk_min_pct and risk_max_pct (see RiskManager::dynamicRiskPct)
        'risk_min_pct'           => '5',      // dynamic risk floor: unproven strategy, or in drawdown
        'risk_max_pct'           => '10',     // dynamic risk ceiling: proven strategy at its equity peak
        'max_open_risk_pct'      => '20',     // total risk of all open trades together, % of balance
        'max_daily_loss_pct'     => '3',      // stop trading for the day after this
        'max_open_trades'        => '3',
        'max_trades_per_day'     => '6',
        'max_consecutive_losses' => '4',      // pause until next UTC day
        'min_rr'                 => '1.5',    // minimum reward:risk
        'min_lot_max_risk_pct'   => '10',     // when the risk-based size is below the broker's minimum lot, take the minimum only if it risks <= this % of balance (and <= 2x the intended risk)
        'max_leverage'           => '10',     // notional / balance cap
        'spread_pips'            => '1.5',    // assumed cost for backtests & paper fills
        // Optimizer acceptance criteria (the "edge" test)
        'opt_min_is_trades'      => '30',
        'opt_min_oos_trades'     => '10',
        'opt_min_oos_expectancy' => '0.10',   // in R per trade
        'opt_min_oos_pf'         => '1.20',
        'opt_min_wf_t'           => '1.0',    // walk-forward replay t-stat needed to paper-trade
        // Live self-check: retire a strategy whose real results go bad
        'live_review_trades'     => '15',
        'live_min_expectancy'    => '-0.10',
    ];

    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            $rows = Db::all('SELECT name, value FROM settings');
            self::$cache = self::DEFAULTS;
            foreach ($rows as $r) {
                self::$cache[$r['name']] = $r['value'];
            }
        }
        return self::$cache;
    }

    public static function get(string $name): string
    {
        return self::all()[$name] ?? '';
    }

    public static function float(string $name): float
    {
        return (float) self::get($name);
    }

    public static function int(string $name): int
    {
        return (int) self::get($name);
    }

    public static function list(string $name): array
    {
        return array_values(array_filter(array_map('trim', explode(',', strtoupper(self::get($name))))));
    }

    public static function timeframes(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', strtolower(self::get('timeframes'))))));
    }

    /** In-memory override for diagnostic runs (not saved). */
    public static function override(string $name, string $value): void
    {
        self::all();
        self::$cache[$name] = $value;
    }

    public static function set(string $name, string $value): void
    {
        if (!array_key_exists($name, self::DEFAULTS)) {
            throw new \InvalidArgumentException("Unknown setting $name");
        }
        if ($name === 'risk_per_trade_pct') {
            $cap = (float) Config::get('max_risk_per_trade_pct', 2);
            if (!is_numeric($value) || (float) $value <= 0 || (float) $value > $cap) {
                throw new \InvalidArgumentException(sprintf(
                    'Risk per trade must be between 0 and %s%% (hard rule). At 30%% risk a winning strategy still wipes out most accounts: run php bin/risksim.php to see why.', $cap
                ));
            }
        }
        if ($name === 'dynamic_risk' && !in_array($value, ['0', '1'], true)) {
            throw new \InvalidArgumentException('dynamic_risk must be 0 (off) or 1 (on)');
        }
        if (in_array($name, ['risk_min_pct', 'risk_max_pct', 'max_open_risk_pct'], true)) {
            $cap = $name === 'max_open_risk_pct' ? 100.0 : (float) Config::get('max_risk_per_trade_pct', 2);
            if (!is_numeric($value) || (float) $value <= 0 || (float) $value > $cap) {
                throw new \InvalidArgumentException("$name must be between 0 and $cap (hard ceiling in config.php: max_risk_per_trade_pct)");
            }
        }
        Db::exec('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$name, $value]);
        self::$cache = null;
    }
}
