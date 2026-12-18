<?php
// MT5 bridge status from the command line (headless servers).
// Usage: php bin/mt5status.php [--use-mt5 | --use-paper]
require __DIR__ . '/_cli.php';
TA\Journal::$echo = false;
use TA\Broker\Mt5Bridge;
use TA\Settings;

$st = Mt5Bridge::state();
$on = Mt5Bridge::online($st);
if (!$st) {
    echo "MT5 bridge: NEVER REPORTED. Check: systemctl status mt5; journalctl -u mt5; MT5 log in MQL5/Logs\n";
} else {
    $a = $st['account'];
    printf("MT5 bridge: %s (last report %ds ago)\n", $on ? 'ONLINE' : 'OFFLINE', time() - $st['last_seen']);
    printf("Account %s on %s (%s) - %s - balance %.2f %s\n", $a['login'] ?? '?', $a['server'] ?? '?', $a['company'] ?? '?',
        Mt5Bridge::isReal($st) ? 'REAL MONEY' : 'DEMO', $a['balance'] ?? 0, $a['currency'] ?? '?');
    foreach ($st['quotes'] as $sym => $q) {
        printf("  %-7s %-10s bid %s ask %s\n", $sym, $q['name'], $q['bid'], $q['ask']);
    }
    printf("Open EA positions: %d\n", count($st['positions']));
}
echo 'Agent mode: ', Settings::get('mode'), "\n";
if (in_array('--use-paper', $argv, true)) {
    Settings::set('mode', 'paper');
    echo "Mode set to paper\n";
} elseif (in_array('--use-mt5', $argv, true)) {
    if (!$on) {
        exit("Not switching: bridge is offline\n");
    }
    if (($st['account']['currency'] ?? '') !== 'USD') {
        exit("Not switching: the MT5 account currency must be USD\n");
    }
    Settings::set('mode', 'mt5');
    TA\Journal::log('system', 'Mode set to mt5 from the command line', [], null, null, 'warn');
    echo "Mode set to mt5: the agent now trades through MetaTrader 5\n";
}
