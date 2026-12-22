<?php
declare(strict_types=1);

namespace TA\Broker;

/** The risk-based position size is smaller than the broker's minimum lot: skip the trade, don't oversize it. */
class BelowMinimumSize extends \RuntimeException
{
}
