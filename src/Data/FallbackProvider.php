<?php
declare(strict_types=1);

namespace TA\Data;

use TA\Journal;

/** Tries the primary source first; if it throws, logs a warning and uses the backup. */
final class FallbackProvider implements Provider
{
    public function __construct(private Provider $primary, private Provider $backup)
    {
    }

    public function candles(string $symbol, string $tf, ?int $since): array
    {
        try {
            return $this->primary->candles($symbol, $tf, $since);
        } catch (\Throwable $e) {
            Journal::log('system', "$symbol $tf: primary data source failed, using backup: " . substr($e->getMessage(), 0, 160), [], null, $symbol, 'warn');
            return $this->backup->candles($symbol, $tf, $since);
        }
    }
}
