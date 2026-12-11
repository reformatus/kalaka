<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Registrations\Api\RegistrationFacts;

/**
 * Everything a confirmation threshold gets (modules-and-extensions.md, "Contracts"): the registration's facts,
 * what it owes in total over all payers as the fee composition says now, and the run's moment. It names no
 * payer: a threshold counts every payer's payments together.
 */
final readonly class ConfirmationThresholdInput
{
    public function __construct(
        public RegistrationFacts $facts,
        public Money $owed,
        public \DateTimeImmutable $now,
    ) {
    }
}
