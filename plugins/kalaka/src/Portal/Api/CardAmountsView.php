<?php

declare(strict_types=1);

namespace Kalaka\Portal\Api;

use Kalaka\Foundation\Api\Money\Money;

/**
 * What a card payment may ask for now, set only while `can.payCard` (the page offers the amounts and the endpoint
 * checks the same limits, `Payments\Api\CardAmountLimits`, so the two cannot disagree). `full` is what is payable now
 * and `max` is the same (no overpaying); `min` is the effective minimum, never above `full`. `advance` is the
 * advance the registrant may pay instead of the whole, null when there is none: the deposit extension fills it
 * with money.md's deposit payment request, max(0, threshold - payments so far), rounded up to the payable unit
 * and capped at the remaining balance, shown only while it is below `full` and at least the card minimum
 * (`min`).
 */
final readonly class CardAmountsView
{
    public function __construct(public Money $full, public ?Money $advance, public Money $min, public Money $max)
    {
    }
}
