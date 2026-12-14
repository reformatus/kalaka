<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Admin\Api\AdminAccess;
use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Actor\Actor;
use Kalaka\Foundation\Api\Actor\Side;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Error\NotFound;
use Kalaka\Foundation\Api\Error\PermissionDenied;
use Kalaka\Foundation\Api\Error\RuleViolation;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Evaluation\Evaluations;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Forms\Api\Forms;
use Kalaka\Ledger\Api\PayerKinds;
use Kalaka\Mail\Api\ActionMail;
use Kalaka\Mail\Api\ActionMails;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Pricing\FeeComposer;
use Kalaka\Pricing\FixedPrice;
use Kalaka\Pricing\FixedPriceRepository;
use Kalaka\Pricing\RetentionRepository;
use Kalaka\Pricing\SetFixedPrice;
use Kalaka\Pricing\SetRetention;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Registrations;

/**
 * How a change of an event's money settings reaches its registrations: preview → confirm → apply, with a
 * report (foundation.md, "Bulk changes"; there is no tariff snapshot, so money always follows the current
 * settings). The preview writes nothing. The apply saves the settings, then re-evaluates each `registered`
 * and `waitlisted` registration in its own transaction; withdrawn and removed ones are left out (default;
 * re-asked in S23). No mail is sent about a changed amount (S34), and the screen is S72's.
 *
 * Owner rule (2026-11-14): once confirmed, a registration never becomes unconfirmed because amounts change
 * later, an apply included. The preview may show the new balance; the apply never unconfirms.
 * TODO(S20): confirmation is not on main yet. When it lands, the apply must keep every confirmed
 * registration confirmed, and a test must prove it after an apply that raises the price.
 */
final class MoneySettings
{
    public function __construct(
        private readonly ?Runner $runner = null,
        private readonly CoreFeeComponents $components = new CoreFeeComponents(),
        private readonly FeeComposer $composer = new FeeComposer(),
        private readonly Events $events = new Events(),
        private readonly Registrations $registrations = new Registrations(),
        private readonly ConfirmationRule $confirmation = new ConfirmationRule(),
        private readonly Confirmations $confirmations = new Confirmations(),
        private readonly ActionMails $mails = new ActionMails(),
        private readonly FixedPriceRepository $prices = new FixedPriceRepository(),
        private readonly RetentionRepository $retention = new RetentionRepository(),
        private readonly FeeComposition $composition = new FeeComposition(),
    ) {
    }

    /** The event's current fixed price; null when it has none. A plain read. */
    public function fixedPrice(int $eventId): ?Money
    {
        return $this->prices->find($eventId)?->amount;
    }

    /** The ID of the event's retention rule (what it keeps when a registration leaves); the default when none. */
    public function retentionId(int $eventId): string
    {
        return (new EventRetention($this->retention))->idOf($eventId);
    }

    /** The event's retention rule; null when the stored ID has no registered rule now (its extension is off). */
    public function retention(int $eventId): ?RetentionRule
    {
        return (new EventRetention($this->retention))->find($eventId);
    }

    /**
     * Composes the registrations the apply would re-evaluate (`keysOf()`) under the current and the proposed
     * settings, without writing: retention included, through the one `FeeComposition::withRetention()`, so a
     * proposed retention rule shows on the registrations that left too. Plain reads, outside any use case. Each row
     * also says whether the registration would be confirmed after the apply, by a dry run of the confirmation rule
     * over the proposed composition, and whether the "confirmed" mail would go: one statement for every current
     * confirmation state, then the payment facts and the manual flag of each registration that is `registered` and
     * not confirmed. It reads payment-derived flags of every registration, so it takes the actor and needs what the
     * apply needs: full access.
     *
     * @return list<PreviewRow>
     * @throws PermissionDenied when the actor lacks full access, as the apply's use case refuses it
     * @throws NotFound when there is no such event
     * @throws InvalidInput when a proposed setting is one the apply would refuse (a negative price, a
     *                       component ID that repeats another's or that no registered component has)
     * @throws SystemFailure when the event's money is blocked by a missing fee component
     * @throws RuleViolation when a charge names a payer kind that would not apply under the proposed settings
     */
    public function preview(int $eventId, ProposedMoneySettings $proposed, Actor $actor): array
    {
        if ($actor->side() !== Side::Admin || !AdminAccess::isFull($actor)) {
            throw new PermissionDenied();
        }
        $this->check($eventId, $proposed);
        $event = $this->events->find($eventId) ?? throw new NotFound();
        $now = $this->runner()->clock()->now();
        $current = $this->components->list();
        $next = $this->components->list($proposed);
        // A component whose preview differs from its stored version hands it over, so the preview shows what the
        // apply's re-evaluation would do even when the file names none of its settings.
        $next = array_map(
            static fn (FeeComponent $component): FeeComponent
                => $component instanceof PreviewableFeeComponent
                    ? $component->forPreview($eventId, $next)
                    : $component,
            $next
        );

        $keys = $this->keysOf($eventId, $proposed);
        $confirmed = $this->confirmations->confirmedOf($eventId, $keys);
        $mailed = $this->mails->isOn($eventId, ActionMail::Confirmed);

        $rows = [];
        foreach ($keys as $key) {
            $facts = $this->registrations->factsOf($key, $event, $now);
            if ($facts === null) {
                continue;
            }
            try {
                $before = $this->composition->withRetention(
                    $facts,
                    $event->currency,
                    $this->composer->compose($facts, $event->currency, $now, $current),
                    $current,
                    $now
                );
                $composedAfter = $this->composition->withRetention(
                    $facts,
                    $event->currency,
                    $this->composer->compose($facts, $event->currency, $now, $next),
                    $next,
                    $now,
                    $proposed->retention === null ? null : RetentionRules::find($proposed->retention)
                );
                $before = self::byPayer($before, $event->currency);
                $after = self::byPayer($composedAfter, $event->currency);
                $confirms = $facts->status === RegistrationStatus::Registered
                    && !($confirmed[$key->code] ?? false)
                    && $this->confirmation->wouldConfirm(
                        new ComposedFee($facts, $event->currency, $composedAfter),
                        $next,
                        $now
                    );
                $rows[] = new PreviewRow($key, $facts->status, $before, $after, null, $confirms, $confirms && $mailed);
            } catch (FeeComponentFailed $failed) {
                $rows[] = new PreviewRow($key, $facts->status, [], [], $failed);
            }
        }

        return $rows;
    }

    /**
     * Saves the proposed settings, the fixed price and the retention rule first, then each component's settings in
     * its own use case
     * in the order given; a failing save stops the apply before any registration is touched, and the saves
     * before it stay. Then it re-evaluates each open registration in a use case of its own. Registrations
     * submitted since the preview are included: the list is read after the save. One failing registration
     * never stops the others.
     *
     * @throws \Kalaka\Foundation\Api\Error\KalakaException when a setting cannot be saved; no registration
     *                                                       is touched
     * @throws PermissionDenied when the actor lacks full access; nothing is read
     * @throws SystemFailure when the event's money is blocked by a missing fee component; nothing is saved
     * @throws RuleViolation when a charge names a payer kind that would not apply under the proposed settings;
     *                       nothing is saved
     */
    public function apply(int $eventId, ProposedMoneySettings $proposed, Actor $actor): ApplyReport
    {
        if ($actor->side() !== Side::Admin || !AdminAccess::isFull($actor)) {
            throw new PermissionDenied();
        }
        $this->check($eventId, $proposed);
        // Every component's save is asked for before anything is written: a settings object may refuse there (it
        // reads what a transaction may not), and then nothing of the apply is written.
        $saves = [];
        foreach ($proposed->components as $settings) {
            $saves[] = $settings->save();
        }
        if ($proposed->fixedPrice !== null) {
            $this->runner()->run(
                new SetFixedPrice(),
                [
                    'event_id' => $eventId,
                    'amount' => $proposed->fixedPrice->amount(),
                    'currency' => $proposed->fixedPrice->currency()->value,
                ],
                $actor
            );
        }

        if ($proposed->retention !== null) {
            $this->runner()->run(
                new SetRetention(),
                ['event_id' => $eventId, 'retention' => $proposed->retention],
                $actor
            );
        }

        foreach ($saves as $save) {
            $this->runner()->run($save->useCase, $save->input, $actor);
        }

        // A component's save can close published forms: declaring the ladder's `price_tier` a required field
        // leaves every form of the event without it closed on serve (`required_field_missing`), and pointing the
        // late fee at a charge key a form holds closes that form (`pointed_charge_field`); turning it off reopens
        // it here too. The list the
        // broken-form warning shows is stored, so it is recomputed here, after the saves committed (Events,
        // "update": the same refresh after a mode change). A fixed price closes nothing, so there is no read
        // to pass in front of the save: the ladder never refuses, it closes and names the forms.
        (new Forms())->refreshBrokenList();

        $items = [];
        foreach ($this->keysOf($eventId, $proposed) as $key) {
            $items[] = $this->retry($key, $actor);
        }

        return new ApplyReport($items);
    }

    /**
     * The registrations an apply of the proposed settings re-evaluates, and the preview shows: the open ones, and,
     * when a new retention rule is proposed, or new settings of the component that is the event's rule (the
     * deposit amount), the withdrawn and removed ones too, since that changes what they owe.
     *
     * @return list<RegistrationKey>
     */
    private function keysOf(int $eventId, ProposedMoneySettings $proposed): array
    {
        $keys = $this->registrations->openOf($eventId);
        if (
            $proposed->retention !== null
            || $proposed->forComponent($this->retentionId($eventId))?->component() instanceof RetentionRule
        ) {
            $keys = [...$keys, ...$this->registrations->leftOf($eventId)];
        }

        return $keys;
    }

    /**
     * Re-evaluates one registration in its own transaction, through Foundation's `Evaluations`: a failed item's
     * retry. A failure that is not retryable also gets the "evaluation failed" flag, so the hourly sweep retries it.
     */
    public function retry(RegistrationKey $key, Actor $actor): ApplyItem
    {
        try {
            // The apply's own re-evaluation: a decision whose deadline moved may judge again (money.md,
            // "Money settings apply").
            (new Evaluations($this->runner))->evaluate($key, $actor, settingsApplied: true);
        } catch (\Throwable $failure) {
            return new ApplyItem($key, $failure);
        }

        return new ApplyItem($key);
    }

    /**
     * Everything the preview and the apply judge before either reads a registration or writes: the settings
     * themselves, the blocked check, then the payer kinds a setting names (D5). The blocked check stays in front
     * of the payer check, as the missing component is the larger problem.
     *
     * @throws InvalidInput on a negative proposed price, a retention rule no one registered, a component ID
     *                       that repeats another's, or one no
     *                       registered component has, so the preview never shows what the apply refuses
     * @throws SystemFailure when the event's money is blocked by a missing fee component
     * @throws RuleViolation when a charge names a payer kind that would not apply to the event
     */
    private function check(int $eventId, ProposedMoneySettings $proposed): void
    {
        if ($proposed->fixedPrice !== null && $proposed->fixedPrice->isNegative()) {
            throw new InvalidInput();
        }
        if ($proposed->retention !== null && RetentionRules::find($proposed->retention) === null) {
            throw new InvalidInput();
        }

        $registered = [];
        foreach ($this->components->list() as $component) {
            $registered[$component->id()] = true;
        }
        unset($registered[FixedPrice::ID]);
        $seen = [];
        foreach ($proposed->components as $settings) {
            $id = $settings->componentId();
            if (isset($seen[$id]) || !isset($registered[$id])) {
                throw new InvalidInput();
            }
            $seen[$id] = true;
        }

        $this->refuseBlocked($eventId);
        $this->checkNamedPayers($eventId, $proposed);
    }

    /**
     * Every payer kind a charge names must apply to the event under the proposed settings: a known kind that
     * applies now or once the settings are saved (the share, switched on in the same file), never one a switch-off
     * would remove. The component answers from its proposed settings, so a file that moves the charge to the
     * participant at the same time is accepted.
     *
     * @throws RuleViolation naming the payer kind that would not apply
     */
    private function checkNamedPayers(int $eventId, ProposedMoneySettings $proposed): void
    {
        $applying = [];
        foreach ((new PayerKinds())->of($eventId, false, $proposed) as $kind) {
            $applying[$kind->id] = true;
        }
        foreach ($this->components->list($proposed) as $component) {
            if (!$component instanceof NamesPayers) {
                continue;
            }
            foreach ($component->namedPayers($eventId) as $payer) {
                if (!isset($applying[$payer])) {
                    $error = new RuleViolation(
                        'The money settings name a payer kind that does not apply to the event: ' . $payer . '.'
                    );
                    throw $error;
                }
            }
        }
    }

    private function runner(): Runner
    {
        return $this->runner ?? Runner::current();
    }

    /**
     * Money settings cannot be previewed or applied while the event's money is blocked: nothing is composed and
     * nothing is saved, and the message names the missing components. The context is a 500's: WP-CLI prints it
     * (the only place the check shows today) and a screen never does (D7).
     *
     * @throws SystemFailure when a component with a non-zero charge amount on the event is not registered now
     */
    private function refuseBlocked(int $eventId): void
    {
        $missing = (new BlockedMoney(components: $this->components))->missingComponents($eventId);
        if ($missing === []) {
            return;
        }
        $error = new SystemFailure(
            "The event's money is blocked by missing fee components: " . implode(', ', $missing) . '.'
        );
        throw $error;
    }

    /**
     * @param array<string, array<string, Money>> $composed
     * @return array<string, Money>
     */
    private static function byPayer(array $composed, Currency $currency): array
    {
        $byPayer = [];
        foreach ($composed as $owed) {
            foreach ($owed as $payer => $amount) {
                $byPayer[$payer] = ($byPayer[$payer] ?? Money::zero($currency))->plus($amount);
            }
        }
        ksort($byPayer);

        return $byPayer;
    }
}
