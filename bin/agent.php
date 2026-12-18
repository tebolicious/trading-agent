<?php
// Run one IPDE cycle. Cron: every minute.
require __DIR__ . '/_cli.php';

// Only one machine may run the agent for a given broker account. Switch this one off with:
//   php bin/runner.php off      (and back on with: php bin/runner.php on)
if (TA\Config::get('agent_enabled', true) === false) {
    TA\Heartbeat::disabled();
    exit(0);
}

$lock = ta_lock('agent');
TA\Heartbeat::start();
try {
    (new TA\Agent())->run();
    TA\Heartbeat::finish(null);
} catch (Throwable $e) {
    TA\Journal::log('system', 'Agent crashed: ' . $e->getMessage(), ['file' => $e->getFile() . ':' . $e->getLine()], null, null, 'error');
    TA\Heartbeat::finish($e->getMessage());
    exit(1);
}
