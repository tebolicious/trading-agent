<?php
// Exness Trader API: read-only account check, and switching the agent to it.
// Usage:
//   php bin/exness.php --set-account=12345678   save the account number from Key Management
//   php bin/exness.php                          read-only check (no orders)
//   php bin/exness.php --use-exness             switch the agent to Exness (demo only unless allow_live_money)
//   php bin/exness.php --use-paper              switch back to the paper account
require __DIR__ . '/_cli.php';
TA\Journal::$echo = false;
use TA\Broker\ExnessBroker;
use TA\Market;
use TA\Settings;

$cfgFile = dirname(__DIR__) . '/config/config.php';
foreach ($argv as $a) {
    if (preg_match('/^--set-account=(\d{3,20})$/', $a, $m)) {
        $s = file_get_contents($cfgFile);
        // only inside the 'exness' => [ ... ] block
        $s2 = preg_replace("/('exness'\\s*=>\\s*\\[[^\\]]*?'account_id'\\s*=>\\s*)'[^']*'/s", "\${1}'{$m[1]}'", $s, 1, $n);
        if (!$n) {
            exit("Could not find exness.account_id in config/config.php\n");
        }
        file_put_contents($cfgFile, $s2);
        echo "Saved account {$m[1]}\n";
        exit(0);
    }
    if ($a === '--use-paper') {
        Settings::set('mode', 'paper');
        exit("Mode set to paper\n");
    }
}

$b = new ExnessBroker();
$acc = $b->account();
$demo = $b->isDemo();
$snap = $b->snapshot();
$st = $snap['account_state'] ?? [];
printf("Account %s (%s) - %s - currency %s, leverage %s, status %s, trading %s\n",
    $acc['account_id'] ?? '?', $acc['account_type'] ?? '?', $demo ? 'DEMO' : 'REAL MONEY',
    $acc['settings']['currency'] ?? '?', $acc['settings']['leverage'] ?? '?', $acc['settings']['account_status'] ?? '?', $acc['settings']['trade_mode'] ?? '?');
printf("Balance %s, equity %s, used margin %s; open positions %d, pending orders %d\n",
    $st['balance'] ?? '?', $st['equity'] ?? '?', $st['used_margin'] ?? '?', count($snap['positions'] ?? []), count($snap['orders'] ?? []));
echo "\nWatchlist instruments (live bid/ask from the last M1 candle):\n";
foreach (Settings::list('watchlist') as $sym) {
    try {
        $c = $b->conditions($sym);
        [$bid, $ask] = $b->quote($sym);
        printf("  %-7s -> %-9s bid %-10s ask %-10s spread %5.1f pips | lot = %s units, min %s, step %s\n",
            $sym, $b->name($sym), $bid, $ask, ($ask - $bid) / Market::pip($sym), $c['contract_size'], $c['volume_min'], $c['volume_step']);
    } catch (Throwable $e) {
        printf("  %-7s %s\n", $sym, $e->getMessage());
    }
}
echo "\nAgent mode: ", Settings::get('mode'), "\n";
if (in_array('--use-exness', $argv, true)) {
    if (!$demo && !TA\Config::get('allow_live_money', false)) {
        exit("NOT switching: this is a REAL-money account and allow_live_money is false.\n");
    }
    if (strtoupper((string) ($acc['settings']['currency'] ?? '')) !== 'USD') {
        exit("NOT switching: the account currency must be USD.\n");
    }
    Settings::set('mode', 'exness');
    TA\Journal::log('system', 'Mode set to exness (' . ($demo ? 'demo' : 'REAL') . ' account ' . ($acc['account_id'] ?? '?') . ')', [], null, null, 'warn');
    echo "Mode set to exness: the agent now trades this account.\n";
}
