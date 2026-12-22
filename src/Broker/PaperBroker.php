<?php
declare(strict_types=1);

namespace TA\Broker;

use TA\Backtester;
use TA\CandleStore;
use TA\Db;
use TA\Market;
use TA\Settings;

/**
 * Demo account simulated in MySQL. Fills at the latest candle close plus the
 * spread; exits are detected from 15-minute candles (or the trade's timeframe),
 * using the same pessimistic rules as the backtester.
 */
final class PaperBroker implements Broker
{
    public function mode(): string
    {
        return 'paper';
    }

    public function balance(): float
    {
        $b = Db::value('SELECT balance FROM paper_account WHERE id=1');
        if ($b === null) {
            $b = Settings::float('starting_balance');
            Db::exec('INSERT INTO paper_account (id, balance) VALUES (1, ?)', [$b]);
        }
        return (float) $b;
    }

    public function minUnits(string $symbol): float
    {
        return \TA\Market::unitStep($symbol);
    }

    public function price(string $symbol): float
    {
        return CandleStore::lastClose($symbol) ?? throw new \RuntimeException("No price for $symbol");
    }

    public function open(string $symbol, array $sig, float $units): array
    {
        $pos = Backtester::open($sig, $this->price($symbol), Market::spread($symbol));
        return ['entry' => $pos['entry'], 'stop' => $pos['stop'], 'target' => $pos['target'], 'ref' => null];
    }

    public function sync(): array
    {
        $closed = [];
        foreach (Db::all("SELECT * FROM trades WHERE mode='paper' AND status='open'") as $t) {
            $dir = $t['side'] === 'buy' ? 1 : -1;
            $pos = ['dir' => $dir, 'stop' => (float) $t['stop_loss'], 'target' => (float) $t['take_profit']];
            $tf = CandleStore::lastTs($t['symbol'], '15m') !== null ? '15m' : $t['timeframe'];
            $s = CandleStore::series($t['symbol'], $tf, 0, (int) $t['opened_at']);
            $expires = $t['expires_at'] !== null ? (int) $t['expires_at'] : null;
            $tfSec = Market::tfSeconds($tf);
            foreach ($s['ts'] as $k => $ts) {
                $exit = Backtester::checkExit($pos, $s['o'][$k], $s['h'][$k], $s['l'][$k]);
                if ($exit === null && $expires !== null && $ts + $tfSec >= $expires) {
                    $exit = [$s['c'][$k], 'time'];
                }
                if ($exit !== null) {
                    $closed[] = $this->close($t, $exit[0], $exit[1], $ts + Market::tfSeconds($tf));
                    break;
                }
            }
        }
        return $closed;
    }

    /** Close a trade at a price (also used for manual close from the dashboard). */
    public function close(array $t, float $exit, string $reason, ?int $ts = null): array
    {
        $dir = $t['side'] === 'buy' ? 1 : -1;
        $pnl = ($exit - (float) $t['entry_price']) * $dir * (float) $t['units'] * Market::usdPer(Market::quote($t['symbol']));
        $r = (float) $t['risk_amount'] > 0 ? $pnl / (float) $t['risk_amount'] : 0.0;
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        Db::exec(
            "UPDATE trades SET status='closed', exit_price=?, pnl=?, r_multiple=?, exit_reason=?, closed_at=? WHERE id=? AND status='open'",
            [$exit, round($pnl, 2), round($r, 3), $reason, $ts ?? time(), $t['id']]
        );
        $this->balance(); // ensure row exists
        Db::exec('UPDATE paper_account SET balance = balance + ? WHERE id=1', [round($pnl, 2)]);
        $pdo->commit();
        return array_merge($t, ['exit' => $exit, 'pnl' => $pnl, 'r' => $r, 'reason' => $reason]);
    }
}
