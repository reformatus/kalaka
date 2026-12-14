<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Decision\DecisionDefault;
use Kalaka\Foundation\Api\Decision\DecisionInput;
use Kalaka\Foundation\Api\Decision\DecisionRule;
use Kalaka\Foundation\Api\Decision\Transition;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Ledger\Api\Ledger;
use Kalaka\Ledger\Api\PaymentFact;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Pricing\ManualConfirmationRecord;
use Kalaka\Pricing\ManualConfirmationRepository;
use Kalaka\Pricing\UnconfirmationRepository;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * Confirmation, a core decision (money.md, "Confirmation"), defined only for `registered` registrations.
 *
 * Each payer with something owed must reach its own threshold: core's is the payer's full target. A fee
 * component may set a registration-wide threshold instead (`ConfirmationThreshold`, through
 * `ConfirmationThresholds`), and then every payer's payments together must reach it. The target comes from the one
 * fee composition, run read-only inside the
 * decision (never from charge lines); the payments come from the Ledger's payment facts. The composition
 * includes the manual charges and discounts (the `manual` fee component), so a payer's target is what it owes
 * now, a discount lowering it. Every payer counts,
 * the congregation too (the owner's ruling 2026-11-10). [UNAPPROVED N1]
 *
 * - → `confirmed` when the payments reach every threshold, the manual flag is set, or nothing is due. Its
 *   effective time is the value date (paid time online) of the payment that reached the last required
 *   threshold, the flag's set time, or the moment of the check when nothing is due; with both payments and
 *   the flag, the earlier, and never before staff's latest unconfirm. [UNAPPROVED N15]
 * - → `unconfirmed` from `confirmed` only by staff's explicit unconfirm (`kalaka/unconfirm`, newer than the
 *   current `confirmed` record), effective at its time: a refund, a later charge or a higher threshold never
 *   unconfirms (the owner's ruling 2026-11-19); a lower threshold can confirm at the next evaluation. That
 *   transition is followed, in the same answer, by the rule's own second check: the flag is revoked by then, so
 *   payments that reach every threshold, or nothing due, confirm the registration again in the same pass. A
 *   later payment or correction that reaches the threshold confirms again too. [UNAPPROVED N9, N12]
 * - No record is the base state: a `registered` registration with none reads `unconfirmed`, derived, never
 *   written (`defaultState()`, the owner's ruling 2026-11-19); other statuses read no state.
 * - Withdrawal or removal closes the sequence: a `confirmed` registration that is no longer `registered` gets
 *   `unconfirmed`, so a restore or admission writes a new `confirmed` record if it qualifies and the old one is
 *   never revived.
 */
final class ConfirmationRule implements DecisionRule
{
    public const KIND = 'confirmation';

    public const CONFIRMED = 'confirmed';

    public const UNCONFIRMED = 'unconfirmed';

    public function __construct(
        private readonly FeeComposition $composition = new FeeComposition(),
        private readonly CoreFeeComponents $components = new CoreFeeComponents(),
        private readonly Ledger $ledger = new Ledger(),
        private readonly ManualConfirmationRepository $flags = new ManualConfirmationRepository(),
        private readonly UnconfirmationRepository $unconfirmations = new UnconfirmationRepository(),
    ) {
    }

    public function kind(): string
    {
        return self::KIND;
    }

    /** Approved by the owner 2026-11-18. */
    public function label(): string
    {
        return 'Visszaigazolás';
    }

    /** Approved by the owner 2026-11-18. */
    public function states(): array
    {
        return [self::CONFIRMED => 'Visszaigazolva', self::UNCONFIRMED => 'Nincs visszaigazolva'];
    }

    /** The marks of the grid and the detail (UX's table, the owner's Q51 (b)). */
    public function marks(): array
    {
        return [
            self::CONFIRMED => ['icon' => 'yes-alt', 'tone' => 'ok'],
            self::UNCONFIRMED => ['icon' => 'marker', 'tone' => ''],
        ];
    }

    /** No record reads `unconfirmed`, and only a `registered` registration has a confirmation state. */
    public function defaultState(): DecisionDefault
    {
        return new DecisionDefault(self::UNCONFIRMED, [RegistrationStatus::Registered]);
    }

    /**
     * What confirmation would decide right after staff's unconfirm, the flag aside: `'payments'` when the
     * payments reach every required threshold, `'nothing_due'` when nothing is due, null otherwise or when the
     * registration does not exist. A dry run of `decide()` in the unconfirmed state; it writes nothing and takes
     * no lock. It is what `ManualConfirmations::reconfirmsOnUnconfirm()` warns with.
     *
     * @return 'payments'|'nothing_due'|null
     * @throws FeeComponentFailed when a component throws or returns something invalid
     */
    public function reconfirmsWith(RegistrationKey $key, \DateTimeImmutable $now): ?string
    {
        $composed = $this->composition->of($key, $now);
        if ($composed === null) {
            return null;
        }
        $below = [];
        $reached = $this->reached(
            $composed,
            $this->components->list(),
            $this->ledger->paymentFactsOf($key),
            $now,
            $below
        );

        return match (true) {
            $reached instanceof PaymentFact => 'payments',
            $reached === true => 'nothing_due',
            default => null,
        };
    }

    /**
     * A dry run of the rule's `confirmed` transition against a given composition (the money settings preview's
     * proposed one): whether a `registered` registration that is not confirmed now would be confirmed, by its
     * payments or its manual flag, by the same check `decide()` makes (`qualifiesBy()`). It reads payment facts
     * and the flag, writes nothing and never looks at the current confirmation state: the caller leaves out a
     * registration that is confirmed already. The components are the ones the composition was made with (the
     * preview's proposed list), so a proposed threshold counts.
     *
     * @param list<FeeComponent> $components
     * @throws FeeComponentFailed when a component throws or returns something invalid
     */
    public function wouldConfirm(ComposedFee $composed, array $components, \DateTimeImmutable $now): bool
    {
        if ($composed->facts->status !== RegistrationStatus::Registered) {
            return false;
        }
        $key = $composed->facts->registration;
        $flag = $this->flags->find($key);
        $below = [];
        $reached = $this->reached($composed, $components, $this->ledger->paymentFactsOf($key), $now, $below);

        return self::qualifiesBy($reached, $flag !== null && $flag->isSet() ? $flag : null);
    }

    /**
     * Confirmation's own check over a composition with a cutoff: whether the payments valued before the deadline
     * reach every required threshold (the per-payer targets or a component's registration-wide threshold, the
     * deposit), or nothing is due. It is the same check `decide()` makes, read by the late fee's judgement
     * (money.md, "Late fee": enough money by the deadline), and writes nothing. A payment's value is its paid time
     * online, else its value date; one valued at the deadline is not before it.
     *
     * @throws FeeComponentFailed when a component throws or returns something invalid
     */
    public function onTimeBy(
        ComposedFee $composed,
        \DateTimeImmutable $deadline,
        \DateTimeImmutable $now,
    ): bool {
        $components = $composed->components === [] ? $this->components->list() : $composed->components;
        $below = [];
        $reached = $this->reached(
            $composed,
            $components,
            $this->ledger->paymentFactsOf($composed->facts->registration),
            $now,
            $below,
            $deadline
        );

        return $reached !== false;
    }

    /**
     * The one check of an unconfirmed registration, shared by `decide()` and the dry run: the payments reach
     * every required threshold (or nothing is due), or the manual flag is set.
     */
    private static function qualifiesBy(PaymentFact|bool $reached, ?ManualConfirmationRecord $flag): bool
    {
        return $reached !== false || $flag !== null;
    }

    public function decide(DecisionInput $input): array
    {
        $key = $input->registration;
        $composed = $this->composition->of($key, $input->now);
        if ($composed === null) {
            return [];
        }
        $current = $input->decisions[self::KIND] ?? null;
        $confirmed = $current !== null && $current->state === self::CONFIRMED;

        if ($composed->facts->status !== RegistrationStatus::Registered) {
            return $confirmed ? [new Transition(self::UNCONFIRMED, $input->now, Subject::registration($key))] : [];
        }

        if (!$confirmed) {
            return $this->qualifies($key, $composed, $input);
        }

        $unconfirmed = $this->unconfirmations->find($key);
        if ($unconfirmed === null || $unconfirmed->unconfirmedAt <= $current->recordedAt) {
            return [];
        }

        // The second check, run in a row with the flag already revoked: payments that reach every threshold, or
        // nothing due, confirm the registration again at once.
        return [
            new Transition(
                self::UNCONFIRMED,
                $unconfirmed->unconfirmedAt,
                new Subject('unconfirmation', $key->eventId, $key->code),
            ),
            ...$this->qualifies($key, $composed, $input),
        ];
    }

    /**
     * The check of an unconfirmed registration: `confirmed` when the payments or the flag qualify, never effective
     * before staff's latest unconfirm.
     *
     * @return list<Transition> none or the one `confirmed`
     */
    private function qualifies(RegistrationKey $key, ComposedFee $composed, DecisionInput $input): array
    {
        $flag = $this->flags->find($key);
        $below = [];
        $reached = $this->reached(
            $composed,
            $this->components->list(),
            $this->ledger->paymentFactsOf($key),
            $input->now,
            $below
        );

        $confirmed = $this->confirmation(
            $key,
            $reached,
            $flag !== null && $flag->isSet() ? $flag : null,
            $input,
        );

        return $confirmed === null ? [] : [$confirmed];
    }

    /**
     * Whether the payments reach every required threshold: the payment fact that reached the last one, true
     * when nothing is due, false when a payer is below its threshold. A registration-wide threshold sums every
     * payer's payments; without one, each payer with something owed reaches its own target.
     *
     * @param list<FeeComponent> $components
     * @param list<PaymentFact> $facts
     * @param array<string, true> $below gets the payers below their threshold
     * @param ?\DateTimeImmutable $paidBefore count only payments valued before this instant (the late fee's cutoff);
     *     null counts every payment
     */
    private function reached(
        ComposedFee $composed,
        array $components,
        array $facts,
        \DateTimeImmutable $now,
        array &$below,
        ?\DateTimeImmutable $paidBefore = null,
    ): PaymentFact|bool {
        $targets = $composed->targets();
        $owed = Money::zero($composed->currency);
        foreach ($targets as $target) {
            $owed = $owed->plus($target);
        }
        $threshold = ConfirmationThresholds::of($components, $composed->facts, $owed, $now);
        if ($threshold !== null) {
            if ($threshold->countsAsZero() || $threshold->isNegative()) {
                return true;
            }
            $reachedBy = self::reachedBy($facts, null, $threshold, $paidBefore);
            if ($reachedBy === null) {
                $below['*'] = true;

                return false;
            }

            return $reachedBy;
        }

        $last = true;
        foreach ($targets as $payer => $target) {
            if ($target->countsAsZero() || $target->isNegative()) {
                continue;
            }
            $reachedBy = self::reachedBy($facts, $payer, $target, $paidBefore);
            if ($reachedBy === null) {
                $below[$payer] = true;
            } elseif ($last === true || $reachedBy->valueAt() > $last->valueAt()) {
                $last = $reachedBy;
            }
        }

        return $below === [] ? $last : false;
    }

    /**
     * The payment fact after which the payer's payments, in value order, reach the threshold and stay there;
     * null when they do not reach it now. A null payer sums every payer's payments in the same order, for a
     * registration-wide threshold.
     *
     * @param list<PaymentFact> $facts ordered by `valueAt()`, then ID
     * @param ?\DateTimeImmutable $paidBefore count only payments valued before this instant; null counts every payment
     */
    private static function reachedBy(
        array $facts,
        ?string $payer,
        Money $threshold,
        ?\DateTimeImmutable $paidBefore = null,
    ): ?PaymentFact {
        $paid = Money::zero($threshold->currency());
        $reachedBy = null;
        foreach ($facts as $fact) {
            if ($payer !== null && $fact->payer !== $payer) {
                continue;
            }
            if ($paidBefore !== null && $fact->valueAt() >= $paidBefore) {
                continue;
            }
            $paid = $paid->minus($fact->amount);
            $short = $threshold->minus($paid);
            $reaches = $short->countsAsZero() || $short->isNegative();
            if (!$reaches) {
                $reachedBy = null;
            } elseif ($reachedBy === null) {
                $reachedBy = $fact;
            }
        }

        return $reachedBy;
    }

    /**
     * The `confirmed` transition when the payments or the flag qualify, else null. It is never effective before
     * staff's latest unconfirm, read only when something qualifies. [UNAPPROVED N15]
     */
    private function confirmation(
        RegistrationKey $key,
        PaymentFact|bool $reached,
        ?ManualConfirmationRecord $flag,
        DecisionInput $input,
    ): ?Transition {
        if (!self::qualifiesBy($reached, $flag)) {
            return null;
        }
        $candidates = [];
        if ($reached instanceof PaymentFact) {
            $candidates[] = [$reached->valueAt(), new Subject('ledger_line', $key->eventId, (string) $reached->id)];
        } elseif ($reached === true) {
            $candidates[] = [$input->now, Subject::registration($key)];
        }
        if ($flag !== null) {
            $candidates[] = [$flag->setAt, new Subject('manual_confirmation', $key->eventId, $key->code)];
        }
        usort($candidates, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $floor = $this->unconfirmations->find($key)?->unconfirmedAt;
        $effectiveAt = $floor !== null && $candidates[0][0] < $floor ? $floor : $candidates[0][0];

        return new Transition(self::CONFIRMED, $effectiveAt, $candidates[0][1]);
    }
}
