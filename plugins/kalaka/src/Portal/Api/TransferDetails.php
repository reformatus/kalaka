<?php

declare(strict_types=1);

namespace Kalaka\Portal\Api;

/**
 * The bank-transfer details (SB-1, SB-2, SB-6): the event's beneficiary and account number as entered, one amount
 * for each payer that still owes (the participant's first, then the others in Ledger's payer order) and the
 * reference, the event's prefix and the reference code.
 */
final readonly class TransferDetails
{
    /** @param non-empty-list<TransferAmount> $amounts */
    public function __construct(
        public string $beneficiary,
        public string $accountNumber,
        public array $amounts,
        public string $reference,
    ) {
    }
}
