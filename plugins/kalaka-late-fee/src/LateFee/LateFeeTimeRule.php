<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Foundation\Api\Periodic\TimeRule;
use Kalaka\Foundation\Api\Periodic\TimeRuleInput;
use Kalaka\Registrations\Api\Registrations;

/**
 * The late fee's time rule (money.md, "Late fee"; D8): named `late_fee`, it names the registrations whose payment
 * due fell in the run's (`since`, `until`] window. The due window is Registrations' own read, free of late-fee
 * terms, so the deposit reminder shares it. An event without a late fee has no candidates; the rule writes
 * nothing, and the evaluation judges the ones it names.
 */
final class LateFeeTimeRule implements TimeRule
{
    public function __construct(
        private readonly LateFeeSettingsRepository $settings = new LateFeeSettingsRepository(),
        private readonly Registrations $registrations = new Registrations(),
    ) {
    }

    public function name(): string
    {
        return 'late_fee';
    }

    public function due(TimeRuleInput $input): array
    {
        $stored = $this->settings->find($input->event->id);
        if ($stored === null || $stored->chargeKey === null) {
            return [];
        }

        return $this->registrations->paymentDueBetween($input->event, $input->since, $input->until);
    }
}
