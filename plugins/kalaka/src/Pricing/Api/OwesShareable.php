<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Registrations\Api\RegistrationFacts;

/**
 * A fee component that publishes what a registration owes for the charges the congregation share may cover
 * (money.md, "Congregation share"): the composer sums it before any stage and passes the sum to every component
 * as `FeeComponentInput::$shareableOwed`, whatever stage the component composes at. Asked with the registration's
 * facts and the event's currency; a plain read of the component's own settings and the facts, it writes nothing.
 */
interface OwesShareable extends FeeComponent
{
    /** In the event's currency. */
    public function shareableOwed(RegistrationFacts $facts, Currency $currency): Money;
}
