<?php
// Switch the agent on or off for THIS machine (config/config.php: agent_enabled).
//   php bin/runner.php status | off | on
// Use "off" on the laptop once the server runs the agent, so two machines never trade one account.
require __DIR__ . '/_cli.php';
$cmd = $argv[1] ?? 'status';
$file = TA_ROOT . '/config/config.php';

if ($cmd === 'on' || $cmd === 'off') {
    $val = $cmd === 'on' ? 'true' : 'false';
    $src = file_get_contents($file);
    if (preg_match("/'agent_enabled'\\s*=>\\s*(true|false)/", $src)) {
        $src = preg_replace("/('agent_enabled'\\s*=>\\s*)(true|false)/", '${1}' . $val, $src, 1);
    } else {
        $src = preg_replace('/return \\[/', "return [\n    'agent_enabled' => $val,   // false = this machine does not run the agent (php bin/runner.php on|off)", $src, 1);
    }
    file_put_contents($file, $src);
    echo "agent_enabled = $val on this machine (" . gethostname() . ")\n";
    if ($cmd === 'off') {
        echo "The cron entry stays, but every cycle now exits at once. Open positions are NOT closed:\n";
        echo "they are managed by whichever machine runs the agent against that broker account.\n";
    }
    exit(0);
}

$enabled = (include $file)['agent_enabled'] ?? true;
$s = TA\Heartbeat::status();
printf("Host %s: agent %s\n", gethostname(), $enabled ? 'ENABLED' : 'DISABLED');
printf("State: %s   mode: %s   last cycle: %s   last error: %s\n", $s['state'], $s['mode'],
    TA\Heartbeat::ago($s['last_cycle_age_s']), $s['last_error'] ?? 'none');
