<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

/** Prevent overlapping cron runs of the same job. */
function ta_lock(string $name)
{
    $fh = fopen(TA_ROOT . "/storage/$name.lock", 'c');
    if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "$name already running\n");
        exit(0);
    }
    return $fh;
}

TA\Journal::$echo = true;
