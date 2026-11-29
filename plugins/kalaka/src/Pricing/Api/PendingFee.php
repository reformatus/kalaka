<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Foundation\Api\Money\Money;

/**
 * A fee a component would take for a selected request that nobody answered yet: the offer's key, its label
 * and the amount it would take, capped as if it were applied in the component's own order. Never composed,
 * never written: the price preview reports it as pending (S75). [UNAPPROVED N1603]
 */
final readonly class PendingFee
{
    public function __construct(
        public string $key,
        public string $label,
        public Money $amount,
    ) {
    }
}
