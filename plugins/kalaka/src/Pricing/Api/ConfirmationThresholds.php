<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Events\Api\Event;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Registrations;

/**
 * The one read of a registration-wide confirmation threshold (money.md, "Confirmation"): the fee
 * components implementing `ConfirmationThreshold` are asked, and the lowest non-null answer wins, held between zero
 * and what the registration owes in total. No component setting one means core's per-payer rule (null). A plain
 * read: it composes nothing and writes nothing.
 */
final class ConfirmationThresholds
{
    /**
     * @param list<FeeComponent> $components the components registered now (or a proposed list, in the preview)
     * @throws \Throwable anything a component throws, which fails the confirmation rule
     */
    public static function of(
        array $components,
        RegistrationFacts $facts,
        Money $owed,
        \DateTimeImmutable $now,
    ): ?Money {
        $input = new ConfirmationThresholdInput($facts, $owed, $now);
        $chosen = null;
        foreach ($components as $component) {
            if (!$component instanceof ConfirmationThreshold) {
                continue;
            }
            $answer = $component->threshold($input);
            if ($answer === null) {
                continue;
            }
            // Money in the owed currency: compareTo() refuses another one.
            $answer->compareTo($owed);
            if ($chosen === null || $answer->isLessThan($chosen)) {
                $chosen = $answer;
            }
        }
        if ($chosen === null) {
            return null;
        }
        if ($chosen->isGreaterThan($owed)) {
            return $owed;
        }

        return $chosen->isNegative() ? Money::zero($owed->currency()) : $chosen;
    }

    /**
     * The threshold the components registered now set (the status page, the transfer block, the card and the mail
     * read here), or null when none does. A plain read.
     *
     * @throws \Throwable anything a component throws
     */
    public static function registered(
        RegistrationFacts $facts,
        Money $owed,
        \DateTimeImmutable $now,
    ): ?Money {
        return self::of((new CoreFeeComponents())->list(), $facts, $owed, $now);
    }

    /**
     * The threshold the components registered now set for the registration, read from the registration's facts, or
     * null when none does. A plain read for a caller that holds no facts of its own.
     *
     * @throws \Throwable anything a component throws
     */
    public static function forRegistration(
        RegistrationKey $key,
        Event $event,
        Money $owed,
        \DateTimeImmutable $now,
    ): ?Money {
        $facts = (new Registrations())->factsOf($key, $event, $now);

        return $facts === null ? null : self::registered($facts, $owed, $now);
    }
}
