<?php
declare(strict_types=1);

// Public "is the agent alive?" endpoint. No login, no balances, no error text.
//   200 = cycles arriving on time (running / degraded)      503 = stale, never started or switched off
// Point an uptime monitor at https://<your-domain>/health.php to be alerted when the agent stops.
require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    $s = TA\Heartbeat::status();
    $alive = in_array($s['state'], ['running', 'degraded'], true);
    http_response_code($alive ? 200 : 503);
    echo json_encode([
        'status'           => $s['state'],
        'host'             => $s['host'],
        'mode'             => $s['mode'],
        'trading_enabled'  => $s['trading_enabled'],
        'last_cycle_age_s' => $s['last_cycle_age_s'],
        'last_ok_age_s'    => $s['last_ok_age_s'],
        'last_error_age_s' => $s['last_error_age_s'],
        'open_trades'      => $s['open_trades'],
        'last_trade_age_s' => $s['last_trade_age_s'],
    ], JSON_PRETTY_PRINT) . "\n";
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['status' => 'error', 'detail' => 'database unreachable']) . "\n";
}
