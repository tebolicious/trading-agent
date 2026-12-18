<?php
// Endpoint for the TradingAgentBridge EA running inside MetaTrader 5.
// Auth: X-Bridge-Token header = mt5_bridge_token in config/config.php.
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
$token = (string) TA\Config::get('mt5_bridge_token', '');
$given = (string) ($_SERVER['HTTP_X_BRIDGE_TOKEN'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strlen($token) < 20 || !hash_equals($token, $given)) {
    http_response_code(403);
    exit("ERR|forbidden\n");
}
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) {
    http_response_code(400);
    exit("ERR|bad json\n");
}
try {
    $lines = TA\Broker\Mt5Bridge::report($in);
    echo "OK\n";
    echo 'SYMBOLS|' . implode(',', TA\Settings::list('watchlist')) . "\n";
    foreach ($lines as $l) {
        echo $l, "\n";
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo 'ERR|', str_replace(["\n", '|'], ' ', $e->getMessage()), "\n";
}
