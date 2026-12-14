<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Ledger\Api\Ledger;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Pricing\FeeComposer;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\Requests;

/**
 * The one fee composition (money.md, "Materializer"), read-only: the event's current settings, the
 * registration's facts and the registered fee components, composed stage by stage. The materializer records
 * its difference; confirmation (later the late fee) runs the same composition
 * inside the decision and writes nothing, so the target never comes from charge lines. [UNAPPROVED N1]
 *
 * A blocked event's money cannot be composed: the check reads which components have a non-zero charge line,
 * never an amount.
 */
final class FeeComposition
{
    public function __construct(
        private readonly CoreFeeComponents $components = new CoreFeeComponents(),
        private readonly FeeComposer $composer = new FeeComposer(),
        private readonly Events $events = new Events(),
        private readonly Registrations $registrations = new Registrations(),
        private readonly Ledger $ledger = new Ledger(),
        private readonly EventRetention $retention = new EventRetention(),
        private readonly Requests $requests = new Requests(),
    ) {
    }

    /**
     * The IDs of the components registered now, and the retention line's: the materializer reverses a recorded
     * line of one of them that the
     * composition no longer names.
     *
     * @return list<string>
     */
    public function componentIds(): array
    {
        return $this->components->lineIds();
    }

    /**
     * The components with a non-zero charge amount on the event that are not registered now (money.md,
     * "Materializer"): while any is, the event's money is blocked.
     *
     * @return list<string> ascending
     */
    public function missingComponents(int $eventId): array
    {
        return (new BlockedMoney($this->ledger, $this->components))->missingComponents($eventId);
    }

    /**
     * What the registration owes now, or null when it or its event does not exist. Reads no ledger line for an
     * amount. With
     * `$becoming`, what it would owe once it has that status: the staff dialogs' preview, the same composition.
     *
     * A blocked event's money cannot be composed (money.md, "Materializer"): it fails as a component that cannot
     * say what is owed, named after the first missing component.
     *
     * @throws FeeComponentFailed when a component throws, returns something invalid, or the event's money is blocked
     */
    public function of(
        RegistrationKey $key,
        \DateTimeImmutable $now,
        ?RegistrationStatus $becoming = null,
    ): ?ComposedFee {
        return $this->composeWith($key, $now, $becoming, $this->components->list());
    }

    /**
     * The same composition with some registered components left out: a decision that judges against the fee
     * without its own charge (money.md, "Late fee": judged with the late charge left out) reads this. The
     * components left out are named by ID; an unknown ID is ignored. Nothing is written.
     *
     * @param list<string> $excluded component IDs to leave out
     * @throws FeeComponentFailed when a component throws, returns something invalid, or the event's money is blocked
     */
    public function ofExcluding(
        RegistrationKey $key,
        \DateTimeImmutable $now,
        array $excluded,
    ): ?ComposedFee {
        $components = array_values(array_filter(
            $this->components->list(),
            static fn (FeeComponent $component): bool => !in_array($component->id(), $excluded, true)
        ));

        return $this->composeWith($key, $now, null, $components);
    }

    /**
     * The same composition over a given component list (a money settings preview's proposed one): the caller
     * names the whole list, so a component that is not of the registered settings composes as it would. Nothing
     * is written.
     *
     * @param list<FeeComponent> $components
     * @throws FeeComponentFailed when a component throws, returns something invalid, or the event's money is blocked
     */
    public function ofComponents(
        RegistrationKey $key,
        \DateTimeImmutable $now,
        array $components,
    ): ?ComposedFee {
        return $this->composeWith($key, $now, null, $components);
    }

    /**
     * @param list<FeeComponent> $components
     * @throws FeeComponentFailed when a component throws, returns something invalid, or the event's money is blocked
     */
    private function composeWith(
        RegistrationKey $key,
        \DateTimeImmutable $now,
        ?RegistrationStatus $becoming,
        array $components,
    ): ?ComposedFee {
        $missing = $this->missingComponents($key->eventId);
        if ($missing !== []) {
            $error = new FeeComponentFailed($missing[0]);
            throw $error;
        }
        $event = $this->events->find($key->eventId);
        if ($event === null) {
            return null;
        }
        $facts = $this->registrations->factsOf($key, $event, $now);
        if ($facts === null) {
            return null;
        }
        if ($becoming !== null) {
            $facts = $facts->becoming($becoming, $now, $this->requests->awaits($key, $becoming));
        }

        return new ComposedFee(
            $facts,
            $event->currency,
            $this->withRetention(
                $facts,
                $event->currency,
                $this->composer->compose($facts, $event->currency, $now, $components),
                $components,
                $now
            ),
            self::stagesOf($components),
            components: $components
        );
    }

    /**
     * Retention (money.md, "Withdrawal, removal and substitution"): a registration that withdrew or was removed owes,
     * per payer, what the event's rule keeps, asked once for every payer together (`RetentionRule::kept()`, with the
     * payers' net payments read from payment facts only and the fee the registration would owe if it were still
     * `registered`, composed from `$components`; null when a component cannot say, which does not fail the leaving)
     * and held to that payer's own payments, so nobody owes more than they paid and nothing is refunded. A
     * registration that is `registered` or `waitlisted` has none; its line, if one was recorded, reads zero and the
     * materializer reverses it.
     *
     * The one place retention is applied: the materializer's composition and the money settings preview both come
     * here. `$rule` is the rule to apply (a proposed one in the preview); null reads the event's saved rule.
     *
     * @param array<string, array<string, Money>> $composed
     * @param list<FeeComponent> $components the components the fee is composed from for the rule's input
     * @return array<string, array<string, Money>>
     * @throws FeeComponentFailed named `retention` when the event's stored rule is not registered, the rule throws, or
     *     it returns something other than Money per payer
     */
    public function withRetention(
        RegistrationFacts $facts,
        Currency $currency,
        array $composed,
        array $components,
        \DateTimeImmutable $now,
        ?RetentionRule $rule = null,
    ): array {
        if ($facts->status !== RegistrationStatus::Withdrawn && $facts->status !== RegistrationStatus::Removed) {
            return $composed;
        }
        $rule ??= $this->retention->ruleOf($facts->registration->eventId);
        // A component in the given list that is the event's rule replaces it, so a preview composes the proposed
        // amount (its own component) rather than the stored one.
        foreach ($components as $component) {
            if ($component instanceof RetentionRule && $component->id() === $rule->id()) {
                $rule = $component;
                break;
            }
        }
        $paid = [];
        foreach ($this->ledger->paymentFactsOf($facts->registration) as $fact) {
            $paid[$fact->payer] = ($paid[$fact->payer] ?? Money::zero($currency))->minus($fact->amount);
        }
        ksort($paid, SORT_STRING);
        try {
            $awaits = $this->requests->awaits($facts->registration, RegistrationStatus::Registered);
            $fee = $this->composer->compose($facts->asIfRegistered($now, $awaits), $currency, $now, $components);
        } catch (FeeComponentFailed) {
            // The leaving does not fail on a fee component: the rule is told it cannot be said.
            $fee = null;
        }
        $kept = [];
        try {
            // A contributed rule is outside code: what it returns is checked, whatever its docblock says.
            /** @var array<mixed> $asked */
            $asked = $rule->kept(new RetentionInput($facts, $currency, $paid, $fee));
            $zero = Money::zero($currency);
            foreach ($asked as $keep) {
                // Money in the input's currency: compareTo() refuses another one.
                if (!$keep instanceof Money) {
                    throw new \UnexpectedValueException('A retention rule returns Money per payer.');
                }
                $keep->compareTo($zero);
            }
            foreach ($paid as $payer => $amount) {
                $keep = $asked[$payer] ?? null;
                if ($keep === null) {
                    continue;
                }
                // Never more than the payer's own payments.
                $keep = $keep->isGreaterThan($amount) ? $amount : $keep;
                if ($keep->isPositive()) {
                    $kept[(string) $payer] = $keep;
                }
            }
        } catch (\Throwable $failure) {
            $error = new FeeComponentFailed(Retention::LINE, $failure);
            throw $error;
        }
        if ($kept !== []) {
            $composed[Retention::LINE] = $kept;
        }

        return $composed;
    }

    /**
     * @param list<FeeComponent> $components
     * @return array<string, FeeStage>
     */
    private static function stagesOf(array $components): array
    {
        $stages = [];
        foreach ($components as $component) {
            $stages[$component->id()] = $component->stage();
        }

        return $stages;
    }
}
