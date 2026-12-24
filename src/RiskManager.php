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
    public static function decide(array $strategy, array $sig, float $price, float $balance, string $mode, float $minUnits = 0.0): array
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

        $open = Db::all('SELECT symbol, side, strategy_id FROM trades WHERE mode=? AND status="open"', [$mode]);
        $checks['open_trades'] = count($open);
        if (count($open) >= Settings::int('max_open_trades')) {
            return $fail('max open trades reached');
        }
        // One open trade per strategy (that is how each was backtested). Different strategies may share a symbol,
        // but never in opposite directions (that just pays the spread twice for no position).
        $sid = (int) ($strategy['id'] ?? 0);
        foreach ($open as $t) {
            if ($sid > 0 && (int) $t['strategy_id'] === $sid) {
                return $fail('this strategy already has an open trade');
            }
            if ($t['symbol'] === $symbol && $t['side'] !== $sig['side']) {
                return $fail("an open $symbol trade points the other way");
            }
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

        // Position size: risk a % of balance; units so that hitting the stop loses exactly that.
        // Hard rule: never risk more than the config ceiling, whatever the setting says
        $cap = (float) Config::get('max_risk_per_trade_pct', 2);
        if (Settings::get('dynamic_risk') === '1') {
            $dyn = self::dynamicRiskPct((int) ($strategy['id'] ?? 0), $balance, $mode);
            $checks['dynamic_risk'] = $dyn;
            $riskPct = min($dyn['pct'], $cap);
        } else {
            $riskPct = min(Settings::float('risk_per_trade_pct'), $cap);
        }
        $riskUsd = $balance * $riskPct / 100;
        // Total risk of everything open, together with this trade, stays under the portfolio cap
        $openRisk = (float) Db::value('SELECT COALESCE(SUM(risk_amount),0) FROM trades WHERE mode=? AND status="open"', [$mode]);
        $checks['open_risk_usd'] = round($openRisk, 2);
        if ($balance > 0 && $openRisk + $riskUsd > $balance * Settings::float('max_open_risk_pct') / 100 + 1e-9) {
            return $fail(sprintf('open risk %.2f + this trade %.2f would exceed %s%% of the balance', $openRisk, $riskUsd, Settings::get('max_open_risk_pct')));
        }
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
        $riskUsdIntended = $riskUsd;
        $riskUsd = $units * $stopFromEntry * $usdPerQuote;
        $checks['leverage'] = round($units * $price * $usdPerQuote / max($balance, 1), 2);
        $checks['risk_pct'] = round(100 * $riskUsd / max($balance, 1), 2); // after the leverage cap and lot rounding
        // Broker minimum lot: never silently oversize. Round up only within a hard risk bound.
        if ($minUnits > 0 && $units + 1e-9 < $minUnits) {
            $riskAtMin = $minUnits * $stopFromEntry * $usdPerQuote;
            $capPct = Settings::float('min_lot_max_risk_pct');
            $checks['min_units'] = $minUnits;
            $checks['risk_at_min_usd'] = round($riskAtMin, 2);
            $levAtMin = $minUnits * $price * $usdPerQuote / max($balance, 1);
            if ($capPct <= 0 || $riskAtMin > $balance * $capPct / 100 + 1e-9 || $riskAtMin > 2 * $riskUsdIntended + 1e-9
                || $levAtMin > Settings::float('max_leverage') + 1e-9
                || $openRisk + $riskAtMin > $balance * Settings::float('max_open_risk_pct') / 100 + 1e-9) {
                $r = $fail(sprintf(
                    'account too small for %s: size %s is below the broker minimum %s, and the minimum would risk %.2f USD (%.1f%% of %.2f) vs %.2f intended',
                    $symbol, $units, $minUnits, $riskAtMin, 100 * $riskAtMin / max($balance, 1), $balance, $riskUsdIntended
                ));
                $r['blocked'] = true;
                return $r;
            }
            $units = $minUnits;
            $riskUsd = $riskAtMin;
            $checks['min_lot_rounded_up'] = true;
            $checks['leverage'] = round($levAtMin, 2);
            $checks['risk_pct'] = round(100 * $riskUsd / max($balance, 1), 2);
        }
        if ($units < $step) {
            return $fail('position size below the minimum unit');
        }

        return ['ok' => true, 'reason' => 'all rules passed', 'units' => $units, 'risk_usd' => round($riskUsd, 2), 'checks' => $checks];
    }

    /**
     * Dynamic risk per trade, between risk_min_pct and risk_max_pct. It only ever steps UP
     * with proof and DOWN with trouble, never up after losses (that would be a martingale):
     *   proof  = the strategy's average R over its last 15 closed trades on this account,
     *            0 below 10 trades, full marks at +0.30R.
     *   health = shrinks as the account falls from its peak (zero at a 20% drawdown) and is
     *            halved after two losing trades in a row.
     * risk = min + (max - min) * proof * health
     *
     * @return array{pct:float, proof:float, health:float, trades:int, avg_r:float, drawdown_pct:float}
     */
    public static function dynamicRiskPct(int $strategyId, float $balance, string $mode): array
    {
        $cap = (float) Config::get('max_risk_per_trade_pct', 2);
        $min = min(Settings::float('risk_min_pct'), $cap);
        $max = min(max(Settings::float('risk_max_pct'), $min), $cap);

        $rs = array_map('floatval', array_column(Db::all(
            'SELECT r_multiple FROM trades WHERE strategy_id=? AND mode=? AND status="closed" AND r_multiple IS NOT NULL ORDER BY closed_at DESC LIMIT 15',
            [$strategyId, $mode]
        ), 'r_multiple'));
        $n = count($rs);
        $avg = $n ? array_sum($rs) / $n : 0.0;
        $proof = $n >= 10 ? max(0.0, min(1.0, $avg / 0.30)) : 0.0;

        // Drawdown of closed-trade equity from its peak on this account
        $cum = $peak = 0.0;
        foreach (Db::all('SELECT pnl FROM trades WHERE mode=? AND status="closed" AND pnl IS NOT NULL ORDER BY closed_at ASC', [$mode]) as $t) {
            $cum += (float) $t['pnl'];
            $peak = max($peak, $cum);
        }
        $below = $peak - $cum;
        $dd = $below > 0 ? $below / max($balance + $below, 1.0) : 0.0;
        $health = max(0.0, 1.0 - $dd / 0.20);

        $last2 = Db::all('SELECT r_multiple FROM trades WHERE mode=? AND status="closed" ORDER BY closed_at DESC LIMIT 2', [$mode]);
        if (count($last2) === 2 && (float) $last2[0]['r_multiple'] <= 0 && (float) $last2[1]['r_multiple'] <= 0) {
            $health *= 0.5;
        }

        return [
            'pct' => round($min + ($max - $min) * $proof * $health, 2),
            'proof' => round($proof, 2), 'health' => round($health, 2), 'trades' => $n,
            'avg_r' => round($avg, 3), 'drawdown_pct' => round(100 * $dd, 1),
        ];
    }
}
