<?php
declare(strict_types=1);

namespace TA;

/**
 * "Is the agent alive?" Every cron cycle records when it started and how it ended, in the
 * settings table (hb_* keys). The dashboard banner and public/health.php read it back.
 *
 *   running   cycles are arriving on time and the last one finished cleanly
 *   degraded  cycles are arriving but the last one crashed (see hb_err)
 *   stale     no cycle for more than STALE_AFTER seconds: cron/server is down
 *   disabled  this machine is switched off on purpose (config agent_enabled = false)
 *   never     no cycle has ever run on this database
 */
final class Heartbeat
{
    public const STALE_AFTER = 180;   // cron runs every 60s, so 3 missed cycles = something is wrong

    public static function start(): void
    {
        self::put(['hb_ts' => (string) time(), 'hb_host' => (string) gethostname()]);
    }

    public static function finish(?string $error): void
    {
        $now = (string) time();
        $row = ['hb_result' => $error === null ? 'ok' : 'error', 'hb_end' => $now];
        if ($error === null) {
            $row['hb_ok'] = $now;
        } else {
            $row['hb_err'] = mb_substr(preg_replace('/\s+/', ' ', strip_tags($error)), 0, 240);
            $row['hb_err_ts'] = $now;
        }
        self::put($row);
    }

    /** Written when this machine is switched off, so the local dashboard says so instead of "stale". */
    public static function disabled(): void
    {
        self::put(['hb_ts' => (string) time(), 'hb_host' => (string) gethostname(), 'hb_result' => 'disabled']);
    }

    public static function status(): array
    {
        $rows = [];
        foreach (Db::all("SELECT name, value FROM settings WHERE name LIKE 'hb\\_%'") as $r) {
            $rows[$r['name']] = $r['value'];
        }
        $now = time();
        $ts = isset($rows['hb_ts']) ? (int) $rows['hb_ts'] : null;
        $ok = isset($rows['hb_ok']) ? (int) $rows['hb_ok'] : null;
        $age = $ts === null ? null : $now - $ts;

        if (Config::get('agent_enabled', true) === false) {
            $state = 'disabled';
        } elseif ($ts === null) {
            $state = 'never';
        } elseif ($age > self::STALE_AFTER) {
            $state = 'stale';
        } elseif (($rows['hb_result'] ?? '') === 'error') {
            $state = 'degraded';
        } else {
            $state = 'running';
        }

        $trade = Db::one("SELECT MAX(opened_at) last_open, SUM(status='open') open_n FROM trades");
        return [
            'state'            => $state,
            'host'             => $rows['hb_host'] ?? null,
            'mode'             => Settings::get('mode'),
            'trading_enabled'  => Settings::get('trading_enabled') === '1',
            'last_cycle_ts'    => $ts,
            'last_cycle_age_s' => $age,
            'last_ok_age_s'    => $ok === null ? null : $now - $ok,
            'last_error'       => $rows['hb_err'] ?? null,
            'last_error_age_s' => isset($rows['hb_err_ts']) ? $now - (int) $rows['hb_err_ts'] : null,
            'open_trades'      => (int) ($trade['open_n'] ?? 0),
            'last_trade_age_s' => !empty($trade['last_open']) ? $now - (int) $trade['last_open'] : null,
        ];
    }

    /** "45s", "12 min", "3 h", "2 d" */
    public static function ago(?int $seconds): string
    {
        if ($seconds === null) {
            return 'never';
        }
        return match (true) {
            $seconds < 90      => $seconds . 's ago',
            $seconds < 5400    => round($seconds / 60) . ' min ago',
            $seconds < 129600  => round($seconds / 3600) . ' h ago',
            default            => round($seconds / 86400) . ' d ago',
        };
    }

    private static function put(array $kv): void
    {
        foreach ($kv as $name => $value) {
            Db::exec('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$name, $value]);
        }
    }
}
