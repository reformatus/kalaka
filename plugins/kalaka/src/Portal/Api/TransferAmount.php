<?php

declare(strict_types=1);

namespace Kalaka\Portal\Api;

use Kalaka\Foundation\Api\Money\Money;

/**
 * One amount of the bank-transfer details: what one payer still owes, rounded up to the payable unit on its own.
 * `payerLabel` is the other payer's label, the one that heads its money table, and null for the participant.
 */
final readonly class TransferAmount
{
    public function __construct(
        public ?string $payerLabel,
        public Money $amount,
    ) {
    }
}
