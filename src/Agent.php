<?php
declare(strict_types=1);

namespace TA;

use TA\Broker\Broker;
use TA\Broker\BrokerFactory;
use TA\Strategy\Registry;

/**
 * One agent cycle (run by cron every few minutes):
 *   0. sync market data
 *   1. MANAGE  - detect trades closed by stop/target, journal the result
 *   2. LEARN   - retire strategies whose live results have gone bad
 *   3. for every active strategy on a newly closed bar:
 *        IDENTIFY -> PREDICT -> DECIDE (risk rules) -> EXECUTE
 */
final class Agent
{
    private Broker $broker;

    public function run(): void
    {
        Journal::log('system', 'Agent cycle start (mode ' . Settings::get('mode') . ')', [], null, null, 'debug');
        $this->syncData();
        $this->broker = BrokerFactory::make();
        $this->manage();
        $this->liveReview();

        if (!Market::isOpen()) {
            Journal::log('system', 'Market closed (weekend) - no new entries', [], null, null, 'debug');
            return;
        }
        $watch = Settings::list('watchlist');
        $tfs = Settings::timeframes();
        $strategies = Db::all("SELECT * FROM strategies WHERE status='active' AND enabled=1 ORDER BY oos_expectancy DESC");
        foreach ($strategies as $st) {
            if (!in_array($st['symbol'], $watch, true) || !in_array($st['timeframe'], $tfs, true)) {
                continue;
            }
            try {
                $this->evaluate($st);
            } catch (\Throwable $e) {
                Journal::log('system', 'Strategy evaluation error: ' . $e->getMessage(), [], (int) $st['id'], $st['symbol'], 'error');
            }
        }
        // keep the journal lean
        Db::exec("DELETE FROM journal WHERE level='debug' AND created_at < NOW() - INTERVAL 14 DAY");
    }

    private function syncData(): void
    {
        foreach (Settings::list('watchlist') as $sym) {
            foreach (Settings::timeframes() as $tf) {
                $last = CandleStore::lastTs($sym, $tf);
                if ($last !== null && time() < $last + 2 * Market::tfSeconds($tf)) {
                    continue; // next candle has not closed yet: nothing new to fetch
                }
                try {
                    CandleStore::sync($sym, $tf);
                } catch (\Throwable $e) {
                    Journal::log('system', "Data sync failed $tf: " . $e->getMessage(), [], null, $sym, 'warn');
                }
            }
        }
    }

    private function manage(): void
    {
        $closed = $this->broker->sync();
        if ($this->broker->mode() !== 'paper') {
            // paper trades opened before switching mode still run to their stop/target
            $closed = array_merge($closed, (new \TA\Broker\PaperBroker())->sync());
        }
        foreach ($closed as $t) {
            Journal::log('manage', sprintf(
                'Trade #%d %s closed by %s at %s: %s%.2f USD (%+.2fR)',
                $t['id'], strtoupper($t['side']), $t['reason'], $t['exit'], $t['pnl'] >= 0 ? '+' : '', $t['pnl'], $t['r']
            ), ['trade_id' => $t['id']], $t['strategy_id'] ? (int) $t['strategy_id'] : null, $t['symbol'], $t['pnl'] >= 0 ? 'info' : 'warn');
        }
    }

    /** Retire a strategy if its last N live trades show negative expectancy. */
    private function liveReview(): void
    {
        $n = Settings::int('live_review_trades');
        $min = Settings::float('live_min_expectancy');
        foreach (Db::all("SELECT id, class, symbol, timeframe FROM strategies WHERE status='active'") as $st) {
            $rs = array_map('floatval', array_column(Db::all(
                "SELECT r_multiple FROM trades WHERE strategy_id=? AND status='closed' ORDER BY closed_at DESC LIMIT $n",
                [$st['id']]
            ), 'r_multiple'));
            if (count($rs) < $n) {
                continue;
            }
            $stats = Stats::fromR($rs);
            if ($stats['expectancy_r'] < $min) {
                $why = sprintf('live expectancy %.2fR over last %d trades (win %.0f%%)', $stats['expectancy_r'], $n, $stats['win_rate']);
                Db::exec("UPDATE strategies SET status='retired', notes=? WHERE id=?", ["retired live: $why", $st['id']]);
                Journal::log('learn', "Strategy RETIRED after going live: $why. The nightly optimizer may re-validate it.", $stats, (int) $st['id'], $st['symbol'], 'warn');
            }
        }
    }

    /** Remember that this strategy could not be sized on this account, so the dashboard can say so. */
    private function noteSizeBlock(int $id, string $reason): void
    {
        Db::exec('REPLACE INTO settings (name, value) VALUES (?, ?)', ["size_block_$id", json_encode(['ts' => time(), 'reason' => $reason])]);
    }

    private function evaluate(array $row): void
    {
        $id = (int) $row['id'];
        $sym = $row['symbol'];
        $tf = $row['timeframe'];
        $strategy = Registry::make($row['class'], json_decode($row['params'], true), $sym);
        $s = CandleStore::series($sym, $tf, $strategy->warmup() + 400);
        $n = count($s['c']);
        if ($n < $strategy->warmup() + 2) {
            Journal::log('identify', "Not enough $tf data ($n bars)", [], $id, $sym, 'warn');
            return;
        }
        $i = $n - 1;
        $barTs = $s['ts'][$i];
        if ((int) $row['last_bar_ts'] === $barTs) {
            return; // already evaluated this bar
        }
        Db::exec('UPDATE strategies SET last_bar_ts=? WHERE id=?', [$barTs, $id]);

        $tfSec = Market::tfSeconds($tf);
        if (time() - ($barTs + $tfSec) > 3 * $tfSec + 600) {
            Journal::log('identify', "Data is stale (last $tf bar " . gmdate('D H:i', $barTs) . ') - skipping', [], $id, $sym, 'warn');
            return;
        }

        $name = $strategy::name();
        $ind = $strategy->prepare($s);

        // IDENTIFY
        $bias = $strategy->bias($s, $ind, $i);
        // PREDICT
        $sig = $strategy->signal($s, $ind, $i);
        if ($sig === null) {
            Journal::log('identify', "$name $tf: {$bias['bias']} - {$bias['why']}; no setup", [], $id, $sym, 'debug');
            return;
        }
        Journal::log('predict', sprintf(
            '%s %s SETUP %s: %s. Bias: %s (%s). Stop %.1f pips, target %.1f pips',
            $name, $tf, strtoupper($sig['side']), $sig['why'], $bias['bias'], $bias['why'],
            $sig['stop_dist'] / Market::pip($sym), $sig['target_dist'] / Market::pip($sym)
        ), ['signal' => $sig, 'bar' => $barTs], $id, $sym);

        // DECIDE
        // Freshness: the backtest enters at the next candle's open, so only act
        // shortly after the signal candle closed (e.g. not right after a restart).
        $lateBy = time() - ($barTs + $tfSec);
        $maxLate = (int) min(7200, max(600, $tfSec / 4));
        if ($lateBy > $maxLate) {
            Journal::log('decide', sprintf('NO TRADE: signal candle closed %d min ago (limit %d min) - entering now would not match the tested rules', intdiv($lateBy, 60), intdiv($maxLate, 60)), [], $id, $sym);
            return;
        }
        $price = $this->broker->price($sym);
        $balance = $this->broker->balance();
        try {
            $minUnits = $this->broker->minUnits($sym);
        } catch (\Throwable $e) {
            $minUnits = 0.0;   // unknown: the broker will still refuse an impossible size
        }
        $d = RiskManager::decide($row, $sig, $price, $balance, $this->broker->mode(), $minUnits);
        if (!empty($d['blocked'])) {
            $this->noteSizeBlock($id, $d['reason']);
        }
        if (!$d['ok']) {
            Journal::log('decide', "NO TRADE: {$d['reason']}", $d['checks'], $id, $sym);
            return;
        }
        Journal::log('decide', sprintf(
            'TAKE TRADE: %s %s units, risking %.2f USD (%.1f%% of %.2f), R:R %.2f',
            strtoupper($sig['side']), number_format($d['units'], Market::unitStep($sym) < 1 ? 2 : 0), $d['risk_usd'], 100 * $d['risk_usd'] / $balance, $balance, $d['checks']['rr']
        ), $d['checks'], $id, $sym);

        // EXECUTE
        try {
            $fill = $this->broker->open($sym, $sig, $d['units']);
        } catch (\TA\Broker\BelowMinimumSize $e) {
            $this->noteSizeBlock($id, $e->getMessage());
            Journal::log('decide', 'NO TRADE: ' . $e->getMessage() . ' - the account is too small to size this trade within the risk limit', $d['checks'], $id, $sym, 'warn');
            return;
        }
        Db::exec('DELETE FROM settings WHERE name=?', ["size_block_$id"]);
        if (isset($fill['units']) && $fill['units'] > 0 && $fill['units'] != $d['units']) {
            // broker rounded the size to its lot step: risk shrinks in proportion
            $d['risk_usd'] = round($d['risk_usd'] * $fill['units'] / $d['units'], 2);
            $d['units'] = $fill['units'];
        }
        $thesis = sprintf(
            "IDENTIFY: %s (%s)\nPREDICT: %s %s\nDECIDE: risk %.2f USD, R:R %.2f, %s units\nEXECUTE: entry %s, stop %s, target %s%s",
            $bias['bias'], $bias['why'], strtoupper($sig['side']), $sig['why'], $d['risk_usd'], $d['checks']['rr'],
            number_format($d['units'], Market::unitStep($sym) < 1 ? 2 : 0), $fill['entry'], $fill['stop'], $fill['target'],
            isset($sig['exit_ts']) ? ', time exit ' . gmdate('Y-m-d H:i', $sig['exit_ts']) . ' UTC' : ''
        );
        $tradeId = Db::insert('trades', [
            'strategy_id' => $id,
            'mode' => $this->broker->mode(),
            'symbol' => $sym,
            'timeframe' => $tf,
            'side' => $sig['side'],
            'units' => $d['units'],
            'entry_price' => round($fill['entry'], 6),
            'stop_loss' => round($fill['stop'], 6),
            'take_profit' => round($fill['target'], 6),
            'risk_amount' => $d['risk_usd'],
            'opened_at' => time(),
            'expires_at' => $sig['exit_ts'] ?? null,
            'broker_ref' => $fill['ref'],
            'thesis' => $thesis,
        ]);
        Journal::log('execute', sprintf(
            'OPENED #%d %s %s @ %s  SL %s  TP %s',
            $tradeId, strtoupper($sig['side']), $sym, $fill['entry'], $fill['stop'], $fill['target']
        ), ['trade_id' => $tradeId] + $fill, $id, $sym);
    }
}
