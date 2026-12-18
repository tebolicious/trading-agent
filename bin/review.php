<?php
// Ask Claude Code to review the last week's performance. Cron: weekly.
require __DIR__ . '/_cli.php';
$lock = ta_lock('review');
try {
    echo TA\ClaudeReview::run((int) ($argv[1] ?? 7)), "\n";
} catch (Throwable $e) {
    TA\Journal::log('learn', 'Claude review failed: ' . $e->getMessage(), [], null, null, 'error');
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
