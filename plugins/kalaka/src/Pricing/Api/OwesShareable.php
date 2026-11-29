<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Registrations\Api\RegistrationFacts;

/**
 * A fee component that publishes what a registration owes for the charges the congregation share may cover
 * (money.md, "Congregation share"): the share takes it into its base through the composition's components,
 * whatever stage it composes at. Asked with the registration's facts and the event's currency, before any stage;
 * a plain read of the component's own settings and the facts, it writes nothing.
 */
interface OwesShareable extends FeeComponent
{
    /** In the event's currency. */
    public function shareableOwed(RegistrationFacts $facts, Currency $currency): Money;
}
