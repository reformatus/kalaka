<?php

declare(strict_types=1);

namespace Kalaka\Foundation\Api\Decision;

use Kalaka\Registrations\Api\RegistrationKey;

/** Everything a rule may read: the registration, the run's moment and the decisions visible to it. */
final readonly class DecisionInput
{
    /**
     * @param array<string, Decision> $decisions the current decision of each visible kind that has one, by kind
     * @param bool $settingsApplied whether a money settings apply triggered this pass: the one time a rule may
     *     judge again when the deadline it judged changed (money.md, "Money settings apply")
     */
    public function __construct(
        public RegistrationKey $registration,
        public \DateTimeImmutable $now,
        public array $decisions,
        public bool $settingsApplied = false,
    ) {
    }
}
