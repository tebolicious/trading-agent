<?php
declare(strict_types=1);

namespace TA;

/**
 * DECIDE step. Hard rules that stop the classic account killers:
 * over-leverage, over-trading, risking too much per trade, revenge trading,
 * forcing trades with poor reward:risk.
 */
final class RiskManager
{
    /**
     * @return array{ok:bool, reason:string, units:float, risk_usd:float, checks:array}
     */
    public static function decide(array $strategy, array $sig, float $price, float $balance, string $mode): array
    {
        $symbol = $strategy['symbol'];
        $checks = [];
        $fail = function (string $reason) use (&$checks): array {
            return ['ok' => false, 'reason' => $reason, 'units' => 0.0, 'risk_usd' => 0.0, 'checks' => $checks];
        };

        if (Settings::get('trading_enabled') !== '1') {
            return $fail('kill switch: trading disabled in settings');
        }

        // Game plan: minimum reward:risk
        $rr = $sig['target_dist'] / $sig['stop_dist'];
        $checks['rr'] = round($rr, 2);
        if ($rr < Settings::float('min_rr') - 1e-9) {
            return $fail(sprintf('R:R %.2f below minimum %.2f', $rr, Settings::float('min_rr')));
        }

        // Costs must be small relative to the stop, otherwise the spread eats the edge
        $spread = Market::spread($symbol);
        if ($sig['stop_dist'] < 3 * $spread) {
            return $fail('stop too tight relative to spread');
        }

        $dayStart = strtotime('today 00:00 UTC');
        $todayPnl = (float) Db::value('SELECT COALESCE(SUM(pnl),0) FROM trades WHERE mode=? AND status="closed" AND closed_at >= ?', [$mode, $dayStart]);
        $startBalance = $balance - $todayPnl;
        $checks['today_pnl'] = round($todayPnl, 2);
        if ($startBalance > 0 && -$todayPnl >= $startBalance * Settings::float('max_daily_loss_pct') / 100) {
            return $fail(sprintf('daily loss limit hit (%.2f USD today) - done for the day', $todayPnl));
        }

        $open = Db::all('SELECT symbol, side FROM trades WHERE mode=? AND status="open"', [$mode]);
        $checks['open_trades'] = count($open);
        if (count($open) >= Settings::int('max_open_trades')) {
            return $fail('max open trades reached');
        }
        if (in_array($symbol, array_column($open, 'symbol'), true)) {
            return $fail("already have an open trade on $symbol");
        }
        // Net currency exposure: long EURUSD + long GBPUSD = 2x short USD. Allow at most 2 in one direction.
        $exposure = [];
        foreach (array_merge($open, [['symbol' => $symbol, 'side' => $sig['side']]]) as $t) {
            $d = $t['side'] === 'buy' ? 1 : -1;
            $exposure[Market::base($t['symbol'])] = ($exposure[Market::base($t['symbol'])] ?? 0) + $d;
            $exposure[Market::quote($t['symbol'])] = ($exposure[Market::quote($t['symbol'])] ?? 0) - $d;
        }
        foreach ($exposure as $cur => $e) {
            if (abs($e) > 2) {
                return $fail("too much correlated exposure to $cur");
            }
        }

        $todayCount = (int) Db::value('SELECT COUNT(*) FROM trades WHERE mode=? AND opened_at >= ?', [$mode, $dayStart]);
        $checks['trades_today'] = $todayCount;
        if ($todayCount >= Settings::int('max_trades_per_day')) {
            return $fail('max trades per day reached (no over-trading)');
        }

        // Emotional control: a losing streak pauses trading for the rest of the day
        $maxStreak = Settings::int('max_consecutive_losses');
        $recent = Db::all('SELECT r_multiple, closed_at FROM trades WHERE mode=? AND status="closed" ORDER BY closed_at DESC LIMIT ' . $maxStreak, [$mode]);
        if (count($recent) === $maxStreak && $recent[0]['closed_at'] >= $dayStart
            && count(array_filter($recent, fn ($t) => (float) $t['r_multiple'] <= 0)) === $maxStreak) {
            return $fail("$maxStreak losses in a row - cooling off until tomorrow");
        }

        // Position size: risk a fixed % of balance; units so that hitting the stop loses exactly that.
        // Hard rule: never risk more than the config ceiling, whatever the setting says
        $riskPct = min(Settings::float('risk_per_trade_pct'), (float) Config::get('max_risk_per_trade_pct', 2));
        $riskUsd = $balance * $riskPct / 100;
        $usdPerQuote = Market::usdPer(Market::quote($symbol));
        $stopFromEntry = $sig['stop_dist'] + $spread;
        $step = Market::unitStep($symbol);
        $units = floor($riskUsd / ($stopFromEntry * $usdPerQuote) / $step) * $step;

        // Leverage cap
        $notionalUsd = $units * $price * $usdPerQuote;
        $maxNotional = $balance * Settings::float('max_leverage');
        if ($notionalUsd > $maxNotional) {
            $units = floor($maxNotional / ($price * $usdPerQuote) / $step) * $step;
            $checks['leverage_capped'] = true;
        }
        $riskUsd = $units * $stopFromEntry * $usdPerQuote;
        $checks['leverage'] = round($units * $price * $usdPerQuote / max($balance, 1), 2);
        if ($units < $step) {
            return $fail('position size below the minimum unit');
        }

        return ['ok' => true, 'reason' => 'all rules passed', 'units' => $units, 'risk_usd' => round($riskUsd, 2), 'checks' => $checks];
    }
}
