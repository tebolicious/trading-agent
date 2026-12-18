<?php
declare(strict_types=1);

namespace TA\Broker;

use TA\Db;
use TA\Market;

/**
 * Shared state of the MetaTrader 5 bridge. The TradingAgentBridge EA (mql5/) runs
 * inside MT5, POSTs account/quotes/positions/deals to public/bridge.php every few
 * seconds, and receives the commands queued here.
 */
final class Mt5Bridge
{
    public const ONLINE_SECONDS = 30;

    public static function state(): ?array
    {
        $r = Db::one('SELECT * FROM bridge_state WHERE id=1');
        if (!$r) {
            return null;
        }
        return [
            'account' => json_decode((string) $r['account'], true) ?: [],
            'quotes' => json_decode((string) $r['quotes'], true) ?: [],
            'positions' => json_decode((string) $r['positions'], true) ?: [],
            'last_seen' => (int) $r['last_seen'],
            'tz_offset' => (int) $r['tz_offset'],
        ];
    }

    public static function online(?array $st = null): bool
    {
        $st ??= self::state();
        return $st !== null && $st['last_seen'] >= time() - self::ONLINE_SECONDS;
    }

    public static function isReal(array $st): bool
    {
        return (int) ($st['account']['trade_mode'] ?? 2) === 2; // ACCOUNT_TRADE_MODE_REAL (unknown = treat as real)
    }

    /** Store one EA report. Returns the command lines to send back. */
    public static function report(array $in): array
    {
        $now = time();
        $off = (int) ($in['tz_offset'] ?? 0);
        $quotes = [];
        foreach ($in['quotes'] ?? [] as $q) {
            $base = strtoupper((string) ($q['base'] ?? ''));
            if ($base === '' || !isset($q['bid'], $q['ask'])) {
                continue;
            }
            $quotes[$base] = $q;
            $last = Db::value('SELECT MAX(ts) FROM bridge_spreads WHERE symbol=?', [$base]);
            if ($last === null || $now - (int) $last >= 60) {
                $pips = ((float) $q['ask'] - (float) $q['bid']) / Market::pip($base);
                Db::exec('INSERT IGNORE INTO bridge_spreads (symbol, ts, spread) VALUES (?,?,?)', [$base, $now, round($pips, 2)]);
            }
        }
        Db::exec(
            'REPLACE INTO bridge_state (id, account, quotes, positions, last_seen, tz_offset) VALUES (1,?,?,?,?,?)',
            [json_encode($in['account'] ?? []), json_encode($quotes), json_encode($in['positions'] ?? []), $now, $off]
        );
        foreach ($in['deals'] ?? [] as $d) {
            Db::exec(
                'INSERT IGNORE INTO bridge_deals (ticket, position_id, symbol, entry, reason, volume, price, profit, commission, swap, fee, ts) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                [$d['ticket'], $d['position'], $d['symbol'], (int) $d['entry'], (int) ($d['reason'] ?? 0), $d['volume'], $d['price'],
                 $d['profit'], $d['commission'] ?? 0, $d['swap'] ?? 0, $d['fee'] ?? 0, (int) $d['time'] - $off]
            );
        }
        foreach ($in['results'] ?? [] as $r) {
            Db::exec(
                "UPDATE bridge_commands SET status=?, result=?, updated_at=? WHERE id=? AND status IN ('sent','pending')",
                [!empty($r['ok']) ? 'done' : 'error', json_encode($r), $now, (int) $r['id']]
            );
        }

        // Commands older than 60 s are stale: the market has moved on since the decision.
        Db::exec("UPDATE bridge_commands SET status='expired', updated_at=? WHERE status='pending' AND created_at < ?", [$now, $now - 60]);
        // Sent but never answered (EA restarted?): give up so a close can be re-sent.
        Db::exec("UPDATE bridge_commands SET status='expired', updated_at=? WHERE status='sent' AND updated_at < ?", [$now, $now - 120]);
        $real = self::isReal(['account' => $in['account'] ?? []]);
        $lines = [];
        foreach (Db::all("SELECT * FROM bridge_commands WHERE status='pending' ORDER BY id") as $c) {
            if ($c['action'] === 'open' && $real && !\TA\Config::get('allow_live_money', false)) {
                Db::exec("UPDATE bridge_commands SET status='error', result=?, updated_at=? WHERE id=?",
                    [json_encode(['msg' => 'real-money account: blocked (allow_live_money is false)']), $now, $c['id']]);
                continue;
            }
            $lines[] = implode('|', ['CMD', $c['id'], $c['action'], $c['symbol'], (string) $c['side'], (string) (float) $c['volume'],
                (string) (float) $c['sl'], (string) (float) $c['tp'], (string) (int) $c['ticket']]);
            Db::exec("UPDATE bridge_commands SET status='sent', updated_at=? WHERE id=?", [$now, $c['id']]);
        }
        return $lines;
    }

    public static function enqueue(array $cmd): int
    {
        $now = time();
        return Db::insert('bridge_commands', $cmd + ['created_at' => $now, 'updated_at' => $now, 'status' => 'pending']);
    }

    /** Wait for the EA to execute a command. Returns the command row (status done/error/pending/sent). */
    public static function await(int $id, int $timeout = 45): array
    {
        $end = time() + $timeout;
        do {
            $c = Db::one('SELECT * FROM bridge_commands WHERE id=?', [$id]);
            if (in_array($c['status'], ['done', 'error', 'expired'], true)) {
                break;
            }
            usleep(500000);
        } while (time() < $end);
        $c['result'] = json_decode((string) $c['result'], true) ?: [];
        return $c;
    }

    /** Average spread (pips) per symbol over the last N days: [symbol => [avg, median, samples]]. */
    public static function spreads(int $days = 7): array
    {
        $out = [];
        foreach (Db::all('SELECT symbol, spread FROM bridge_spreads WHERE ts >= ? ORDER BY symbol, spread', [time() - $days * 86400]) as $r) {
            $out[$r['symbol']][] = (float) $r['spread'];
        }
        foreach ($out as $s => $v) {
            $out[$s] = ['avg' => array_sum($v) / count($v), 'median' => $v[intdiv(count($v), 2)], 'samples' => count($v)];
        }
        return $out;
    }
}
