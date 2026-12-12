<?php

declare(strict_types=1);

namespace Kalaka\Ledger\Api;

use Kalaka\Pricing\Api\ProposedMoneySettings;

/**
 * What a payer-kind source gets (modules-and-extensions.md, "Contracts": one immutable input per point): the
 * event, and the money settings a preview or an apply proposes, when there are any, so a source answers whether
 * its kind applies under the proposed settings too (the share, turned on or off in the same file). A plain read
 * gives null and the source answers from the stored settings.
 */
final readonly class PayerKindInput
{
    public function __construct(
        public int $eventId,
        public ?ProposedMoneySettings $proposed = null,
    ) {
    }
}
