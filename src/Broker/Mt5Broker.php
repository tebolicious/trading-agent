<?php
declare(strict_types=1);

namespace TA\Broker;

use TA\Backtester;
use TA\Config;
use TA\Db;
use TA\Journal;

/**
 * Orders through MetaTrader 5 (e.g. Exness) via the TradingAgentBridge EA.
 * Prices, spreads, balance and fills come from the broker itself.
 */
final class Mt5Broker implements Broker
{
    private array $st;

    public function __construct()
    {
        $st = Mt5Bridge::state();
        if (!Mt5Bridge::online($st)) {
            throw new \RuntimeException('MT5 bridge offline: no report from the TradingAgentBridge EA in the last '
                . Mt5Bridge::ONLINE_SECONDS . ' s. Is MT5 running with the EA attached and AutoTrading on?');
        }
        $cur = strtoupper((string) ($st['account']['currency'] ?? ''));
        if ($cur !== 'USD') {
            throw new \RuntimeException("MT5 account currency is $cur: the agent sizes risk in USD, so use a USD account");
        }
        $this->st = $st;
    }

    public function mode(): string
    {
        return 'mt5';
    }

    public function balance(): float
    {
        return (float) $this->st['account']['balance'];
    }

    private function quote(string $symbol): array
    {
        $q = $this->st['quotes'][$symbol] ?? null;
        if (!$q || (float) $q['bid'] <= 0) {
            throw new \RuntimeException("No MT5 quote for $symbol (is it in Market Watch?)");
        }
        return $q;
    }

    public function minUnits(string $symbol): float
    {
        return \TA\Market::unitStep($symbol);
    }

    public function price(string $symbol): float
    {
        $q = $this->quote($symbol);
        return ((float) $q['bid'] + (float) $q['ask']) / 2;
    }

    public function open(string $symbol, array $sig, float $units): array
    {
        if (Mt5Bridge::isReal($this->st) && !Config::get('allow_live_money', false)) {
            throw new \RuntimeException('This MT5 account is a REAL-money account and allow_live_money is false in config/config.php');
        }
        $q = $this->quote($symbol);
        $bid = (float) $q['bid'];
        $ask = (float) $q['ask'];
        $digits = (int) $q['digits'];
        $contract = (float) $q['contract'];
        $step = (float) $q['vstep'];
        $lots = floor($units / $contract / $step + 1e-9) * $step;
        if ($lots < (float) $q['vmin']) {
            throw new \RuntimeException(sprintf('%s units = %.4f lots, below the broker minimum of %s lots', $units, $units / $contract, $q['vmin']));
        }
        $lots = min($lots, (float) $q['vmax']);
        // Same rules as the backtest: levels from the mid price, entry pays the real spread
        $pos = Backtester::open($sig, ($bid + $ask) / 2, $ask - $bid);
        $sl = round($pos['stop'], $digits);
        $tp = round($pos['target'], $digits);
        $minDist = (int) $q['stops'] * (float) $q['point'];
        $ref = $sig['side'] === 'buy' ? $bid : $ask; // the side the position closes on
        if ($minDist > 0 && (abs($ref - $sl) < $minDist || abs($ref - $tp) < $minDist)) {
            throw new \RuntimeException("Stop or target closer than the broker's minimum distance for $symbol");
        }
        $id = Mt5Bridge::enqueue(['action' => 'open', 'symbol' => $symbol, 'side' => $sig['side'], 'volume' => $lots, 'sl' => $sl, 'tp' => $tp]);
        $c = Mt5Bridge::await($id);
        $filledUnits = $lots * $contract;
        if ($c['status'] === 'done') {
            $r = $c['result'];
            return ['entry' => (float) $r['price'], 'stop' => $sl, 'target' => $tp, 'ref' => (string) $r['ticket'],
                    'units' => (float) ($r['volume'] ?? $lots) * $contract];
        }
        if ($c['status'] === 'sent') {
            // EA took the order but has not answered yet: record it, sync() will attach the ticket.
            Journal::log('execute', "MT5 order #$id sent but not yet confirmed - will reconcile", [], null, $symbol, 'warn');
            return ['entry' => $pos['entry'], 'stop' => $sl, 'target' => $tp, 'ref' => "cmd:$id", 'units' => $filledUnits];
        }
        if ($c['status'] === 'pending') {
            Db::exec("UPDATE bridge_commands SET status='cancelled', updated_at=? WHERE id=? AND status='pending'", [time(), $id]);
        }
        throw new \RuntimeException("MT5 order not placed ({$c['status']}): " . ($c['result']['msg'] ?? 'EA did not respond'));
    }

    public function sync(): array
    {
        $closed = [];
        $open = [];
        foreach ($this->st['positions'] as $p) {
            $open[(string) $p['ticket']] = $p;
        }
        foreach (Db::all("SELECT * FROM trades WHERE mode='mt5' AND status='open'") as $t) {
            $ticket = (string) $t['broker_ref'];
            if (str_starts_with($ticket, 'cmd:')) {
                $c = Db::one('SELECT * FROM bridge_commands WHERE id=?', [(int) substr($ticket, 4)]);
                $r = json_decode((string) ($c['result'] ?? ''), true) ?: [];
                if ($c && $c['status'] === 'done' && !empty($r['ticket'])) {
                    Db::exec('UPDATE trades SET broker_ref=?, entry_price=? WHERE id=?', [(string) $r['ticket'], $r['price'], $t['id']]);
                    $ticket = (string) $r['ticket'];
                } elseif ($p = $this->byComment('TA' . substr($ticket, 4), $open)) {
                    // EA filled it but the answer was lost: the position carries the command id
                    Db::exec('UPDATE trades SET broker_ref=?, entry_price=? WHERE id=?', [(string) $p['ticket'], $p['open'], $t['id']]);
                    $ticket = (string) $p['ticket'];
                } elseif ($c && in_array($c['status'], ['error', 'expired', 'cancelled'], true)) {
                    Db::exec("UPDATE trades SET status='cancelled', exit_reason='not filled', closed_at=? WHERE id=?", [time(), $t['id']]);
                    continue;
                } else {
                    continue;
                }
            }
            if (isset($open[$ticket])) {
                if ($t['expires_at'] !== null && time() >= (int) $t['expires_at']) {
                    $this->requestClose($t, $ticket);
                }
                continue;
            }
            if ($this->st['last_seen'] < (int) $t['opened_at'] + 5) {
                continue; // no report since the trade opened yet
            }
            $deals = Db::all('SELECT * FROM bridge_deals WHERE position_id=? ORDER BY ts', [$ticket]);
            $outs = array_filter($deals, fn ($d) => (int) $d['entry'] !== 0);
            if (!$outs) {
                continue; // closing deal not reported yet
            }
            $pnl = 0.0;
            $vol = 0.0;
            $px = 0.0;
            foreach ($deals as $d) {
                $pnl += (float) $d['profit'] + (float) $d['commission'] + (float) $d['swap'] + (float) $d['fee'];
            }
            foreach ($outs as $d) {
                $vol += (float) $d['volume'];
                $px += (float) $d['price'] * (float) $d['volume'];
            }
            $last = end($outs);
            $reason = match ((int) $last['reason']) { 4 => 'stop', 5 => 'target', default => $t['expires_at'] !== null && (int) $last['ts'] >= (int) $t['expires_at'] - 120 ? 'time' : 'closed' };
            $exit = $vol > 0 ? $px / $vol : (float) $last['price'];
            $r = (float) $t['risk_amount'] > 0 ? $pnl / (float) $t['risk_amount'] : 0.0;
            Db::exec(
                "UPDATE trades SET status='closed', exit_price=?, pnl=?, r_multiple=?, exit_reason=?, closed_at=? WHERE id=? AND status='open'",
                [$exit, round($pnl, 2), round($r, 3), $reason, (int) $last['ts'], $t['id']]
            );
            $closed[] = array_merge($t, ['exit' => $exit, 'pnl' => $pnl, 'r' => $r, 'reason' => $reason]);
        }
        return $closed;
    }

    private function byComment(string $comment, array $open): ?array
    {
        foreach ($open as $p) {
            if (($p['comment'] ?? '') === $comment) {
                return $p;
            }
        }
        return null;
    }

    private function requestClose(array $t, string $ticket): void
    {
        $busy = Db::value("SELECT COUNT(*) FROM bridge_commands WHERE action='close' AND ticket=? AND status IN ('pending','sent')", [$ticket]);
        if (!$busy) {
            Mt5Bridge::enqueue(['action' => 'close', 'symbol' => $t['symbol'], 'ticket' => $ticket, 'trade_id' => $t['id']]);
            Journal::log('manage', "Trade #{$t['id']}: time exit - close sent to MT5", [], $t['strategy_id'] ? (int) $t['strategy_id'] : null, $t['symbol']);
        }
    }

    /** Manual close from the dashboard. */
    public function closeTrade(array $t): void
    {
        $ticket = (string) $t['broker_ref'];
        if (!ctype_digit($ticket)) {
            throw new \RuntimeException('Trade has no MT5 ticket yet');
        }
        $id = Mt5Bridge::enqueue(['action' => 'close', 'symbol' => $t['symbol'], 'ticket' => $ticket, 'trade_id' => $t['id']]);
        $c = Mt5Bridge::await($id, 30);
        if ($c['status'] !== 'done') {
            throw new \RuntimeException('MT5 close not confirmed: ' . ($c['result']['msg'] ?? $c['status']));
        }
    }
}
