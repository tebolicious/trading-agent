<?php
declare(strict_types=1);

namespace TA;

use TA\Strategy\Registry;

/**
 * Walk-forward test = an honest "demo account replay" of the agent's own process.
 *
 * History is cut into folds. In each fold the agent picks the best parameters
 * using ONLY the past (train window) with the same edge gate it uses live, then
 * trades the next window it has never seen (test window). Then it rolls forward.
 * Only the test-window trades count, so every trade reported was out-of-sample.
 *
 * replay() then runs all those trades through a demo account with the real risk
 * rules (1% risk, max open trades, one trade per symbol, currency exposure,
 * daily loss limit, losing-streak pause).
 */
final class WalkForward
{
    /** [train bars, test bars] per timeframe */
    public const WINDOWS = [
        '5m'  => [4000, 1000],  // ~2 weeks train, ~3.5 days test (Yahoo keeps only 60 days)
        '15m' => [2000, 500],   // ~3 weeks train, ~1 week test (Yahoo keeps only 60 days)
        '1h'  => [4000, 500],   // ~8 months train, ~1 month test
        '1d'  => [750, 125],    // ~3 years train, ~6 months test
    ];

    public static function run(string $key, string $symbol, string $tf): ?array
    {
        $s = CandleStore::series($symbol, $tf);
        $n = count($s['c']);
        [$train, $test] = self::WINDOWS[$tf];
        $folds = [];
        for ($a = 0; $a + $train < $n; $a += $test) {
            $folds[] = [$a, $a + $train, min($a + $train + $test, $n)];
        }
        if (count($folds) < 2) {
            return null;
        }

        $spread = Market::spread($symbol);
        $minRr = Settings::float('min_rr');
        $minTrades = Settings::int('opt_min_is_trades');
        $minExp = Settings::float('opt_min_oos_expectancy');
        // Daily bars give fewer trades per window; scale the minimum sample down.
        if ($tf === '1d') {
            $minTrades = (int) max(10, $minTrades / 2);
        }

        $best = array_fill(0, count($folds), null);
        foreach (Registry::combos($key) as $combo) {
            if (isset($combo['rr']) && $combo['rr'] < $minRr) {
                continue;
            }
            $st = Registry::make($key, $combo, $symbol);
            $ind = $st->prepare($s); // indicators are causal, so computing once is safe
            foreach ($folds as $k => [$a, $b, $e]) {
                $is = Stats::fromR(array_column(Backtester::run($st, $s, $spread, $a, $b, $ind), 'r'));
                if ($is['trades'] < $minTrades || $is['expectancy_r'] < $minExp) {
                    continue;
                }
                $score = Stats::score($is);
                if ($best[$k] === null || $score > $best[$k]['score']) {
                    $best[$k] = [
                        'score' => $score,
                        'params' => $st->p,
                        'is' => $is,
                        'trades' => Backtester::run($st, $s, $spread, $b, $e, $ind),
                    ];
                }
            }
        }

        $trades = [];
        foreach ($best as $k => $f) {
            foreach ($f['trades'] ?? [] as $t) {
                $trades[] = $t + ['symbol' => $symbol, 'tf' => $tf, 'class' => $key, 'fold' => $k];
            }
        }
        return [
            'class' => $key,
            'symbol' => $symbol,
            'tf' => $tf,
            'folds' => count($folds),
            'active_folds' => count(array_filter($best)),
            'from' => $s['ts'][$folds[0][1]],
            'to' => $s['ts'][$n - 1],
            'trades' => $trades,
            'stats' => self::stats(array_column($trades, 'r')),
        ];
    }

    /** Stats plus a t-statistic: is the average R distinguishable from zero? */
    public static function stats(array $rs): array
    {
        $st = Stats::fromR($rs);
        $n = count($rs);
        $sd = 0.0;
        if ($n > 1) {
            $m = $st['expectancy_r'];
            $sd = sqrt(array_sum(array_map(fn ($r) => ($r - $m) ** 2, $rs)) / ($n - 1));
        }
        $st['t_stat'] = $n > 1 && $sd > 0 ? $st['expectancy_r'] / ($sd / sqrt($n)) : 0.0;
        return $st;
    }

    /**
     * Run out-of-sample trades through a demo account with the live risk rules.
     * Trade R-multiples are applied to the risk amount set at entry (compounding).
     */
    public static function replay(array $trades, float $start): array
    {
        usort($trades, fn ($x, $y) => [$x['entry_ts'], $x['exit_ts']] <=> [$y['entry_ts'], $y['exit_ts']]);
        $riskPct = Settings::float('risk_per_trade_pct');
        $maxOpen = Settings::int('max_open_trades');
        $maxPerDay = Settings::int('max_trades_per_day');
        $dailyLoss = Settings::float('max_daily_loss_pct');
        $maxStreak = Settings::int('max_consecutive_losses');

        $balance = $peak = $start;
        $maxDdPct = 0.0;
        $open = [];
        $taken = [];
        $skipped = [];
        $dayPnl = [];
        $dayCount = [];
        $streak = 0;
        $streakDay = null;
        $curve = [[$trades[0]['entry_ts'] ?? 0, $start]];

        $closeUntil = function (int $ts) use (&$open, &$balance, &$peak, &$maxDdPct, &$taken, &$dayPnl, &$streak, &$streakDay, &$curve): void {
            usort($open, fn ($x, $y) => $x['exit_ts'] <=> $y['exit_ts']);
            while ($open && $open[0]['exit_ts'] <= $ts) {
                $t = array_shift($open);
                $pnl = $t['r'] * $t['risk'];
                $balance += $pnl;
                $day = gmdate('Y-m-d', $t['exit_ts']);
                $dayPnl[$day] = ($dayPnl[$day] ?? 0) + $pnl;
                $streak = $pnl <= 0 ? $streak + 1 : 0;
                $streakDay = $day;
                $peak = max($peak, $balance);
                $maxDdPct = max($maxDdPct, 100 * ($peak - $balance) / $peak);
                $taken[] = $t + ['pnl' => $pnl, 'balance' => $balance];
                $curve[] = [$t['exit_ts'], $balance];
            }
        };

        foreach ($trades as $t) {
            $closeUntil($t['entry_ts']);
            $day = gmdate('Y-m-d', $t['entry_ts']);
            $dayStartBal = $balance - ($dayPnl[$day] ?? 0);
            $why = null;
            if (count($open) >= $maxOpen) {
                $why = 'max open trades';
            } elseif (in_array($t['symbol'], array_column($open, 'symbol'), true)) {
                $why = 'already in symbol';
            } elseif (($dayCount[$day] ?? 0) >= $maxPerDay) {
                $why = 'max trades per day';
            } elseif (-($dayPnl[$day] ?? 0) >= $dayStartBal * $dailyLoss / 100) {
                $why = 'daily loss limit';
            } elseif ($streak >= $maxStreak && $streakDay === $day) {
                $why = 'losing streak pause';
            } else {
                $exp = [];
                foreach (array_merge($open, [$t]) as $o) {
                    $d = $o['side'] === 'buy' ? 1 : -1;
                    $exp[Market::base($o['symbol'])] = ($exp[Market::base($o['symbol'])] ?? 0) + $d;
                    $exp[Market::quote($o['symbol'])] = ($exp[Market::quote($o['symbol'])] ?? 0) - $d;
                }
                if (max(array_map('abs', $exp)) > 2) {
                    $why = 'currency exposure';
                }
            }
            if ($why !== null) {
                $skipped[$why] = ($skipped[$why] ?? 0) + 1;
                continue;
            }
            $dayCount[$day] = ($dayCount[$day] ?? 0) + 1;
            $open[] = $t + ['risk' => $balance * $riskPct / 100];
        }
        $closeUntil(PHP_INT_MAX);

        $rs = array_column($taken, 'r');
        $years = max((end($curve)[0] - $curve[0][0]) / (365.25 * 86400), 1 / 12);
        $monthly = [];
        foreach ($taken as $t) {
            $m = gmdate('Y-m', $t['exit_ts']);
            $monthly[$m] = ($monthly[$m] ?? 0) + $t['pnl'];
        }
        return [
            'start' => $start,
            'end' => $balance,
            'return_pct' => 100 * ($balance / $start - 1),
            'cagr_pct' => 100 * (($balance / $start) ** (1 / $years) - 1),
            'max_dd_pct' => $maxDdPct,
            'years' => $years,
            'skipped' => $skipped,
            'stats' => self::stats($rs),
            'months' => count($monthly),
            'green_months' => count(array_filter($monthly, fn ($v) => $v > 0)),
            'curve' => $curve,
        ];
    }
}
