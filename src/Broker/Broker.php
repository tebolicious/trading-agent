<?php
declare(strict_types=1);

namespace TA\Broker;

interface Broker
{
    public function mode(): string;

    public function balance(): float;

    /** Current mid price for a symbol. */
    public function price(string $symbol): float;

    /** Smallest position the broker accepts for a symbol, in units (0 = no known minimum). */
    public function minUnits(string $symbol): float;

    /**
     * Place a market order with stop loss and take profit.
     * @return array{entry:float, stop:float, target:float, ref:?string}
     */
    public function open(string $symbol, array $sig, float $units): array;

    /** Detect trades closed by stop/target. Returns closed trade rows. */
    public function sync(): array;
}
