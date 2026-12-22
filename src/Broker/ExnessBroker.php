<?php
declare(strict_types=1);

namespace TA\Broker;

use TA\Backtester;
use TA\Config;
use TA\Data\ExnessClient;
use TA\Db;
use TA\Journal;

/**
 * Orders through the Exness Trader API (no MetaTrader needed).
 * Prices for sizing/levels come from the latest Exness M1 bid/ask candle.
 */
final class ExnessBroker implements Broker
{
    private ExnessClient $api;
    private ?array $account = null;
    private ?array $snapshot = null;
    private array $conditions = [];
    private ?array $names = null;

    public function __construct(?ExnessClient $api = null)
    {
        $this->api = $api ?? new ExnessClient();
    }

    public function mode(): string
    {
        return 'exness';
    }

    public function client(): ExnessClient
    {
        return $this->api;
    }

    public function account(): array
    {
        return $this->account ??= $this->api->call('GET', '/v1/configuration/accounts/{account_id}/account');
    }

    public function isDemo(): bool
    {
        return ($this->account()['is_demo'] ?? false) === true;
    }

    public function snapshot(bool $fresh = false): array
    {
        if ($fresh || $this->snapshot === null) {
            $d = $this->api->call('GET', '/v1/trading/accounts/{account_id}/snapshot');
            $this->snapshot = $d['snapshot'] ?? $d;
        }
        return $this->snapshot;
    }

    public function balance(): float
    {
        $cur = strtoupper((string) ($this->account()['settings']['currency'] ?? ''));
        if ($cur !== 'USD') {
            throw new \RuntimeException("Exness account currency is $cur: the agent sizes risk in USD, so use a USD account");
        }
        return (float) ($this->snapshot()['account_state']['balance'] ?? 0);
    }

    /** Broker instrument name for an agent symbol (EURUSD -> EURUSD or EURUSDm ...). */
    public function name(string $symbol): string
    {
        if ($this->names === null) {
            $this->names = [];
            $list = $this->api->call('GET', '/v1/configuration/accounts/{account_id}/instruments', ['tradable_only' => 'true'])['instruments'] ?? [];
            foreach ($list as $i) {
                $n = is_array($i) ? (string) ($i['instrument'] ?? $i['name'] ?? '') : (string) $i;
                if ($n !== '') {
                    $this->names[] = $n;
                }
            }
        }
        if (in_array($symbol, $this->names, true)) {
            return $symbol;
        }
        $best = null;
        foreach ($this->names as $n) {
            if (str_starts_with($n, $symbol) && strlen($n) <= strlen($symbol) + 4 && ($best === null || strlen($n) < strlen($best))) {
                $best = $n;
            }
        }
        return $best ?? throw new \RuntimeException("Exness has no tradable instrument for $symbol");
    }

    public function conditions(string $symbol): array
    {
        return $this->conditions[$symbol] ??= $this->api->call('GET',
            '/v1/configuration/accounts/{account_id}/instruments/' . rawurlencode($this->name($symbol)) . '/conditions');
    }

    public function minUnits(string $symbol): float
    {
        $c = $this->conditions($symbol);
        return (float) $c['volume_min'] * (float) $c['contract_size'];
    }

    /** Latest bid/ask from the last closed-or-forming M1 candle: [bid, ask]. */
    public function quote(string $symbol): array
    {
        $d = $this->api->call('GET', '/v1/market-data/accounts/{account_id}/candles', [
            'instrument' => $this->name($symbol), 'timeframe' => 'M1',
            'from' => gmdate('Y-m-d\TH:i:s\Z', time() - 1800), 'to' => gmdate('Y-m-d\TH:i:s\Z'), 'price_type' => 'both',
        ]);
        $c = end($d['candles']) ?: null;
        if (!$c || !isset($c['bid']['close'], $c['ask']['close'])) {
            throw new \RuntimeException("No Exness quote for $symbol");
        }
        return [(float) $c['bid']['close'], (float) $c['ask']['close']];
    }

    public function price(string $symbol): float
    {
        [$bid, $ask] = $this->quote($symbol);
        return ($bid + $ask) / 2;
    }

    /** Lots for a size in units, respecting volume_min / volume_step. */
    public static function lots(float $units, array $c): float
    {
        $contract = (float) $c['contract_size'];
        $min = (float) $c['volume_min'];
        $step = (float) $c['volume_step'];
        $want = $units / $contract;
        if ($want + 1e-9 < $min) {
            throw new BelowMinimumSize(sprintf('%s units = %.4f lots, below the Exness minimum of %s lots', $units, $want, $c['volume_min']));
        }
        $lots = $min + floor(($want - $min) / $step + 1e-9) * $step;
        return min($lots, (float) $c['volume_max']);
    }

    private static function fmt(float $v, int $digits): string
    {
        return number_format($v, $digits, '.', '');
    }

    public function open(string $symbol, array $sig, float $units): array
    {
        if (!$this->isDemo() && !Config::get('allow_live_money', false)) {
            throw new \RuntimeException('This Exness account is REAL MONEY and allow_live_money is false in config/config.php');
        }
        $c = $this->conditions($symbol);
        $digits = (int) $c['point_digits'];
        $volStepDigits = max(0, (int) ceil(-log10((float) $c['volume_step'] ?: 0.01)));
        $lots = self::lots($units, $c);
        [$bid, $ask] = $this->quote($symbol);
        $pos = Backtester::open($sig, ($bid + $ask) / 2, $ask - $bid);   // same rules as the backtest
        $sl = round($pos['stop'], $digits);
        $tp = round($pos['target'], $digits);

        $before = array_column($this->snapshot(true)['positions'] ?? [], 'position_id');
        $idem = 'ta-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
        $ack = $this->api->call('POST', '/v1/trading/accounts/{account_id}/positions', [], [
            'instrument' => $this->name($symbol),
            'side' => $sig['side'],
            'volume' => self::fmt($lots, $volStepDigits),
            'stop_loss_price' => self::fmt($sl, $digits),
            'take_profit_price' => self::fmt($tp, $digits),
            'comment' => 'edge-agent',
        ], $idem);
        $op = (string) ($ack['operation_id'] ?? '');
        $status = $this->waitOperation($op);
        if (in_array($status['status'] ?? '', ['rejected', 'failed'], true)) {
            throw new \RuntimeException('Exness rejected the order: ' . ($status['error_message'] ?? '?') . (isset($status['description']) ? ' - ' . $status['description'] : ''));
        }
        $units = $lots * (float) $c['contract_size'];
        for ($i = 0; $i < 6; $i++) {
            foreach ($this->snapshot(true)['positions'] ?? [] as $p) {
                if (!in_array($p['position_id'], $before, true) && $p['instrument'] === $this->name($symbol) && $p['direction'] === $sig['side']) {
                    return ['entry' => (float) $p['open_price'], 'stop' => $sl, 'target' => $tp, 'ref' => (string) $p['position_id'], 'units' => $units];
                }
            }
            sleep(1);
        }
        Journal::log('execute', "Exness operation $op accepted but position not visible yet - will reconcile", [], null, $symbol, 'warn');
        return ['entry' => $sig['side'] === 'buy' ? $ask : $bid, 'stop' => $sl, 'target' => $tp, 'ref' => "op:$op", 'units' => $units];
    }

    private function waitOperation(string $op, int $timeout = 20): array
    {
        if ($op === '') {
            return [];
        }
        $end = time() + $timeout;
        do {
            $s = $this->api->call('GET', '/v1/trading/accounts/{account_id}/operations/' . rawurlencode($op));
            if (($s['status'] ?? 'pending') !== 'pending') {
                return $s;
            }
            usleep(700000);
        } while (time() < $end);
        return $s ?? [];
    }

    public function sync(): array
    {
        $trades = Db::all("SELECT * FROM trades WHERE mode='exness' AND status='open'");
        if (!$trades) {
            return [];
        }
        $open = [];
        foreach ($this->snapshot(true)['positions'] ?? [] as $p) {
            $open[(string) $p['position_id']] = $p;
        }
        $claimed = array_column($trades, 'broker_ref');
        $closed = [];
        foreach ($trades as $t) {
            $ref = (string) $t['broker_ref'];
            if (str_starts_with($ref, 'op:')) {
                $s = $this->api->call('GET', '/v1/trading/accounts/{account_id}/operations/' . rawurlencode(substr($ref, 3)));
                if (in_array($s['status'] ?? '', ['rejected', 'failed'], true)) {
                    Db::exec("UPDATE trades SET status='cancelled', exit_reason='not filled', closed_at=? WHERE id=?", [time(), $t['id']]);
                    continue;
                }
                foreach ($open as $id => $p) {
                    if (!in_array($id, $claimed, true) && $p['instrument'] === $this->name($t['symbol']) && $p['direction'] === $t['side']) {
                        Db::exec('UPDATE trades SET broker_ref=?, entry_price=? WHERE id=?', [$id, $p['open_price'], $t['id']]);
                        $ref = (string) $id;
                        $claimed[] = $ref;
                        break;
                    }
                }
                if (str_starts_with($ref, 'op:')) {
                    continue;
                }
            }
            if (isset($open[$ref])) {
                if ($t['expires_at'] !== null && time() >= (int) $t['expires_at']) {
                    $this->closePosition($ref);
                    Journal::log('manage', "Trade #{$t['id']}: time exit - close sent to Exness", [], $t['strategy_id'] ? (int) $t['strategy_id'] : null, $t['symbol']);
                }
                continue;
            }
            $deals = $this->deals((int) $t['opened_at'] - 300, $ref);
            $outs = array_filter($deals, fn ($d) => ($d['type'] ?? '') === 'close');
            if (!$outs) {
                continue; // closing deal not visible yet
            }
            $pnl = 0.0;
            foreach ($deals as $d) {
                $pnl += (float) ($d['profit']['amount'] ?? 0) + (float) ($d['commission'] ?? 0);
            }
            $vol = 0.0;
            $px = 0.0;
            foreach ($outs as $d) {
                $vol += (float) $d['volume'];
                $px += (float) $d['price'] * (float) $d['volume'];
            }
            $last = end($outs);
            $exit = $vol > 0 ? $px / $vol : (float) $last['price'];
            $closedAt = strtotime((string) $last['create_time']) ?: time();
            $dStop = abs($exit - (float) $t['stop_loss']);
            $dTp = abs($exit - (float) $t['take_profit']);
            $tol = abs((float) $t['take_profit'] - (float) $t['stop_loss']) * 0.05;
            $reason = $t['expires_at'] !== null && $closedAt >= (int) $t['expires_at'] - 120 ? 'time'
                : ($dStop <= $tol ? 'stop' : ($dTp <= $tol ? 'target' : 'closed'));
            $r = (float) $t['risk_amount'] > 0 ? $pnl / (float) $t['risk_amount'] : 0.0;
            Db::exec(
                "UPDATE trades SET status='closed', exit_price=?, pnl=?, r_multiple=?, exit_reason=?, closed_at=? WHERE id=? AND status='open'",
                [$exit, round($pnl, 2), round($r, 3), $reason, $closedAt, $t['id']]
            );
            $closed[] = array_merge($t, ['exit' => $exit, 'pnl' => $pnl, 'r' => $r, 'reason' => $reason]);
        }
        return $closed;
    }

    /** All deals of one position since $from (unix). */
    private function deals(int $from, string $positionId): array
    {
        $out = [];
        $cursor = null;
        do {
            $q = ['from' => gmdate('Y-m-d\TH:i:s\Z', $from), 'to' => gmdate('Y-m-d\TH:i:s\Z', time() + 60), 'limit' => 200];
            if ($cursor) {
                $q['cursor'] = $cursor;
            }
            $d = $this->api->call('GET', '/v1/history/accounts/{account_id}/deals', $q);
            // The API answers {items: [{event_time, deal: {...}}], has_more}; older code expected a flat 'deals' list.
            $rows = $d['items'] ?? $d['deals'] ?? [];
            foreach ($rows as $row) {
                $x = $row['deal'] ?? $row;
                if ((string) ($x['position_id'] ?? '') === $positionId) {
                    $out[] = $x;
                }
            }
            $cursor = !empty($d['has_more']) ? ($d['next_cursor'] ?? $d['cursor'] ?? null) : null;
        } while ($cursor && count($rows) > 0);
        return $out;
    }

    public function closePosition(string $positionId): array
    {
        $ack = $this->api->call('DELETE', '/v1/trading/accounts/{account_id}/positions/' . rawurlencode($positionId), [], null,
            'ta-close-' . $positionId . '-' . gmdate('YmdHi'));
        return $this->waitOperation((string) ($ack['operation_id'] ?? ''));
    }

    /** Manual close from the dashboard. */
    public function closeTrade(array $t): void
    {
        $ref = (string) $t['broker_ref'];
        if (!ctype_digit($ref)) {
            throw new \RuntimeException('Trade has no Exness position id yet');
        }
        $s = $this->closePosition($ref);
        if (in_array($s['status'] ?? '', ['rejected', 'failed'], true)) {
            throw new \RuntimeException('Exness close rejected: ' . ($s['error_message'] ?? '?'));
        }
    }
}
