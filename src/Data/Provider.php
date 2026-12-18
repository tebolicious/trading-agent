<?php
declare(strict_types=1);

namespace TA\Data;

interface Provider
{
    /**
     * Return CLOSED candles as a list of [ts, open, high, low, close, volume]
     * (ts = bar open time, unix seconds UTC), oldest first.
     * $since = null means "as much history as the source allows".
     */
    public function candles(string $symbol, string $tf, ?int $since): array;
}
