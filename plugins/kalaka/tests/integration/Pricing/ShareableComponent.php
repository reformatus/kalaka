<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Pricing;

use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\OwesShareable;
use Kalaka\Registrations\Api\RegistrationFacts;

/** A test component that publishes a shareable amount for the composer to sum, and owes nothing itself. */
final class ShareableComponent implements OwesShareable
{
    public function __construct(
        private readonly string $id,
        private readonly FeeStage $stage,
        private readonly string $shareable,
        private readonly ?\Throwable $failure = null,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function stage(): FeeStage
    {
        return $this->stage;
    }

    public function targets(FeeComponentInput $input): FeeTargets
    {
        return FeeTargets::none();
    }

    public function shareableOwed(RegistrationFacts $facts, Currency $currency): Money
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return Money::of($this->shareable, $currency);
    }
}
