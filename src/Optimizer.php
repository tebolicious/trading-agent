<?php
declare(strict_types=1);

namespace TA;

use TA\Strategy\Registry;

/**
 * The learning loop. For every market (symbol x timeframe) and strategy class:
 *   1. split history: first 70% = in-sample (IS), last 30% = out-of-sample (OOS)
 *   2. try every parameter combination on IS, keep the best few
 *   3. test those on OOS data they have never seen
 *   4. a strategy is ACTIVATED only if it still shows an edge on OOS
 *      (positive expectancy, profit factor, enough trades)
 *   5. otherwise it is RETIRED (no trading) and the reason is journaled
 * Run nightly so the agent keeps adapting as markets change.
 */
final class Optimizer
{
    private const IS_FRACTION = 0.7;
    private const FINALISTS = 3;

    public static function runAll(?callable $progress = null): array
    {
        $runId = gmdate('YmdHis');
        $summary = [];
        foreach (Settings::list('watchlist') as $symbol) {
            foreach (Settings::timeframes() as $tf) {
                foreach (array_diff(array_keys(Registry::CLASSES), Registry::RESEARCH_ONLY) as $key) {
                    if (!Registry::supports($key, $tf)) {
                        continue;
                    }
                    try {
                        $summary[] = self::optimize($runId, $key, $symbol, $tf);
                    } catch (\Throwable $e) {
                        Journal::log('learn', "Optimizer failed for $key: " . $e->getMessage(), [], null, $symbol, 'error');
                        $summary[] = ['class' => $key, 'symbol' => $symbol, 'tf' => $tf, 'result' => 'error: ' . $e->getMessage()];
                    }
                    if ($progress) {
                        $progress(end($summary));
                    }
                }
            }
        }
        return $summary;
    }

    public static function optimize(string $runId, string $key, string $symbol, string $tf): array
    {
        $label = ['class' => $key, 'symbol' => $symbol, 'tf' => $tf];
        $pinned = Db::value('SELECT pinned FROM strategies WHERE class=? AND symbol=? AND timeframe=?', [$key, $symbol, $tf]);
        if ((int) $pinned === 1) {
            return $label + ['result' => 'pinned forward trial - left unchanged'];
        }
        $s = CandleStore::series($symbol, $tf);
        $n = count($s['c']);
        if ($n < 600) {
            return $label + ['result' => "skipped: only $n candles"];
        }
        $split = (int) floor($n * self::IS_FRACTION);
        $spread = Market::spread($symbol);
        $minRr = Settings::float('min_rr');
        $riskPct = Settings::float('risk_per_trade_pct');

        // 1-2. In-sample search
        $results = [];
        foreach (Registry::combos($key) as $combo) {
            if (isset($combo['rr']) && $combo['rr'] < $minRr) {
                continue; // violates the game plan
            }
            $st = Registry::make($key, $combo, $symbol);
            $ind = $st->prepare($s);
            $isStats = Stats::fromR(array_column(Backtester::run($st, $s, $spread, 0, $split, $ind), 'r'), $riskPct);
            if ($isStats['trades'] < Settings::int('opt_min_is_trades') || $isStats['expectancy_r'] < Settings::float('opt_min_oos_expectancy')) {
                continue;
            }
            $results[] = ['params' => $st->p, 'is' => $isStats];
        }
        usort($results, fn ($a, $b) => Stats::score($b['is']) <=> Stats::score($a['is']));
        $finalists = array_slice($results, 0, self::FINALISTS);

        // 3. Out-of-sample validation
        $best = null;
        foreach ($finalists as $k => $f) {
            $oos = Stats::fromR(array_column(Backtester::run(Registry::make($key, $f['params'], $symbol), $s, $spread, $split), 'r'), $riskPct);
            $finalists[$k]['oos'] = $oos;
            $pass = $oos['trades'] >= Settings::int('opt_min_oos_trades')
                && $oos['expectancy_r'] >= Settings::float('opt_min_oos_expectancy')
                && $oos['profit_factor'] >= Settings::float('opt_min_oos_pf');
            if ($pass && ($best === null || Stats::score($oos) > Stats::score($best['oos']))) {
                $best = $finalists[$k];
            }
        }

        foreach ($finalists as $f) {
            $sel = $best !== null && $f['params'] === $best['params'] ? 1 : 0;
            self::saveBacktest($runId, $key, $symbol, $tf, $f['params'], 'in', $s['ts'][0], $s['ts'][$split - 1], $f['is'], 0);
            self::saveBacktest($runId, $key, $symbol, $tf, $f['params'], 'out', $s['ts'][$split], $s['ts'][$n - 1], $f['oos'], $sel);
        }

        // 4-5. Promote or retire
        $existing = Db::one('SELECT * FROM strategies WHERE class=? AND symbol=? AND timeframe=?', [$key, $symbol, $tf]);
        if ($best === null) {
            $why = $finalists ? 'no parameter set kept an edge out-of-sample' : 'no parameter set had an edge in-sample';
            if ($existing && $existing['status'] === 'active') {
                Db::exec("UPDATE strategies SET status='retired', notes=? WHERE id=?", [$why, $existing['id']]);
                Journal::log('learn', Registry::CLASSES[$key]::name() . " $tf RETIRED: $why", [], (int) $existing['id'], $symbol, 'warn');
            }
            return $label + ['result' => "no edge ($why)"];
        }

        // 6. Walk-forward gate: the agent's whole selection process, replayed
        //    window by window over history, must also have made money.
        $wf = WalkForward::run($key, $symbol, $tf);
        $wfSt = $wf['stats'] ?? null;
        if ($wfSt === null || $wfSt['trades'] < 30 || $wfSt['expectancy_r'] <= 0 || $wfSt['t_stat'] < Settings::float('opt_min_wf_t')) {
            $why = $wfSt === null
                ? 'not enough history for a walk-forward test'
                : sprintf('walk-forward replay failed: %d trades, %+.2fR, t %+.2f', $wfSt['trades'], $wfSt['expectancy_r'], $wfSt['t_stat']);
            if ($existing && $existing['status'] === 'active') {
                Db::exec("UPDATE strategies SET status='retired', notes=? WHERE id=?", [$why, $existing['id']]);
                Journal::log('learn', Registry::CLASSES[$key]::name() . " $tf RETIRED: $why", [], (int) $existing['id'], $symbol, 'warn');
            }
            return $label + ['result' => "no edge ($why)"];
        }

        $oos = $best['oos'];
        $row = [
            'params' => json_encode($best['params']),
            'oos_expectancy' => round($oos['expectancy_r'], 3),
            'oos_win_rate' => round($oos['win_rate'], 2),
            'oos_trades' => $oos['trades'],
            'notes' => sprintf('IS %.2fR / OOS %.2fR PF %.2f / walk-forward %+.2fR t %+.1f (%d trades)', $best['is']['expectancy_r'], $oos['expectancy_r'], $oos['profit_factor'], $wfSt['expectancy_r'], $wfSt['t_stat'], $wfSt['trades']),
        ];
        $isNews = !$existing || $existing['status'] !== 'active' || json_decode($existing['params'], true) != $best['params'];
        if ($existing) {
            // Don't flip an active strategy for a marginally different set: only
            // replace params when the new set is clearly better OOS.
            $keepOld = $existing['status'] === 'active'
                && json_decode($existing['params'], true) != $best['params']
                && $existing['oos_expectancy'] !== null
                && self::reevaluate($key, $existing['params'], $s, $split, $spread, $riskPct, $symbol) >= $oos['expectancy_r'] - 0.05;
            if ($keepOld) {
                return $label + ['result' => 'kept current active params (still competitive)'];
            }
            Db::exec(
                "UPDATE strategies SET params=?, oos_expectancy=?, oos_win_rate=?, oos_trades=?, notes=?, status='active' WHERE id=?",
                [$row['params'], $row['oos_expectancy'], $row['oos_win_rate'], $row['oos_trades'], $row['notes'], $existing['id']]
            );
            $id = (int) $existing['id'];
        } else {
            $id = Db::insert('strategies', $row + ['class' => $key, 'symbol' => $symbol, 'timeframe' => $tf, 'status' => 'active', 'enabled' => 1]);
        }
        Journal::log('learn', sprintf(
            '%s %s ACTIVATED: OOS %d trades, win %.0f%%, expectancy %.2fR, PF %.2f',
            Registry::CLASSES[$key]::name(), $tf, $oos['trades'], $oos['win_rate'], $oos['expectancy_r'], $oos['profit_factor']
        ), ['params' => $best['params'], 'oos' => $oos, 'is' => $best['is']], $id, $symbol, $isNews ? 'info' : 'debug');   // re-confirming the same active set is not news

        return $label + ['result' => sprintf('ACTIVE  OOS: %d trades, win %.0f%%, exp %.2fR, PF %.2f | WF %d trades %+.2fR t %+.2f', $oos['trades'], $oos['win_rate'], $oos['expectancy_r'], $oos['profit_factor'], $wfSt['trades'], $wfSt['expectancy_r'], $wfSt['t_stat'])];
    }

    private static function reevaluate(string $key, string $paramsJson, array $s, int $split, float $spread, float $riskPct, ?string $symbol = null): float
    {
        $st = Registry::make($key, json_decode($paramsJson, true), $symbol);
        return Stats::fromR(array_column(Backtester::run($st, $s, $spread, $split), 'r'), $riskPct)['expectancy_r'];
    }

    public static function saveBacktest(string $runId, string $key, string $symbol, string $tf, array $params, string $sample, int $from, int $to, array $st, int $selected): void
    {
        Db::insert('backtests', [
            'run_id' => $runId,
            'class' => $key,
            'symbol' => $symbol,
            'timeframe' => $tf,
            'params' => json_encode($params),
            'sample' => $sample,
            'period_from' => $from,
            'period_to' => $to,
            'trades' => $st['trades'],
            'win_rate' => round($st['win_rate'], 2),
            'avg_win_r' => round($st['avg_win_r'], 3),
            'avg_loss_r' => round($st['avg_loss_r'], 3),
            'expectancy_r' => round($st['expectancy_r'], 3),
            'profit_factor' => round(min($st['profit_factor'], 99), 3),
            'net_r' => round($st['net_r'], 3),
            'max_dd_r' => round($st['max_dd_r'], 3),
            'return_pct' => round($st['return_pct'], 2),
            'selected' => $selected,
        ]);
    }
}
