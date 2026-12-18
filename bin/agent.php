<?php
// Run one IPDE cycle. Cron: every 5 minutes.
require __DIR__ . '/_cli.php';
$lock = ta_lock('agent');
try {
    (new TA\Agent())->run();
} catch (Throwable $e) {
    TA\Journal::log('system', 'Agent crashed: ' . $e->getMessage(), ['file' => $e->getFile() . ':' . $e->getLine()], null, null, 'error');
    exit(1);
}
