<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Decision\DecisionDefault;
use Kalaka\Foundation\Api\Decision\DecisionInput;
use Kalaka\Foundation\Api\Decision\DecisionRule;
use Kalaka\Foundation\Api\Decision\Transition;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * The late fee decision (money.md, "Late fee"; D3, D4, D12, D13, D18, D19): one record per event with a setting,
 * judged when the registration becomes `registered`, when its deadline passes, when it is restored or admitted,
 * and again only when a payment before the judged deadline turns `late` into `on_time` or a money settings apply
 * changes the deadline. A changed answer or event setting alone judges nothing again. Its effective time is the
 * deadline it judged; leaving closes it back to `open` at the leaving's moment. It writes nothing; the evaluation
 * writes its transitions.
 */
final class LateFeeRule implements DecisionRule
{
    public const KIND = 'late_fee';

    /** Not yet due. */
    public const OPEN = 'open';

    /** Enough money was valued before the deadline, or a confirmation took effect before it. */
    public const ON_TIME = 'on_time';

    /** The deadline passed and the registration was neither exempt nor on time; the charge is owed. */
    public const LATE = 'late';

    /** Manually confirmed, or a price tier the setting does not list; never charged. */
    public const EXEMPT = 'exempt';

    /** The judgement, and the setting a preview injects instead of the stored one. */
    private readonly LateFeeJudgement $judgement;

    private readonly ?LateFeeSetting $proposedSetting;

    /**
     * @param ?LateFeeSetting $proposedSetting a money settings preview's setting, in place of the stored one
     * @param ?list<\Kalaka\Pricing\Api\FeeComponent> $components the preview's proposed components, which its
     *     on-time check composes with
     */
    public function __construct(
        private readonly Events $events = new Events(),
        private readonly Registrations $registrations = new Registrations(),
        private readonly LateFeeSettingsRepository $settings = new LateFeeSettingsRepository(),
        ?LateFeeJudgement $judgement = null,
        ?LateFeeSetting $proposedSetting = null,
        ?array $components = null,
    ) {
        $this->judgement = $judgement ?? new LateFeeJudgement(components: $components);
        $this->proposedSetting = $proposedSetting;
    }

    public function kind(): string
    {
        return self::KIND;
    }

    /** D21 of #371, approved by the owner 2026-12-12. */
    public function label(): string
    {
        return 'Késedelmi díj';
    }

    /** D21 of #371, approved by the owner 2026-12-12. */
    public function states(): array
    {
        return [
            self::OPEN => 'Még nem dőlt el',
            self::ON_TIME => 'Nincs, időben fizetett',
            self::LATE => 'Van, nem fizetett időben',
            self::EXEMPT => 'Mentes',
        ];
    }

    /** D20: `late` warns, `on_time` checks; `open` and `exempt` have no mark. */
    public function marks(): array
    {
        return [
            self::ON_TIME => ['icon' => 'yes-alt', 'tone' => 'ok'],
            self::LATE => ['icon' => 'warning', 'tone' => 'warning'],
        ];
    }

    /** An event without a late fee has no record, so the kind declares no base state. */
    public function defaultState(): ?DecisionDefault
    {
        return null;
    }

    public function decide(DecisionInput $input): array
    {
        $key = $input->registration;
        $event = $this->events->find($key->eventId);
        if ($event === null) {
            return [];
        }
        if ($this->proposedSetting !== null) {
            $setting = $this->proposedSetting;
        } else {
            $stored = $this->settings->find($key->eventId);
            if ($stored === null || $stored->chargeKey === null) {
                return [];
            }
            $setting = $stored->setting();
        }
        if ($setting->chargeKey === null) {
            return [];
        }
        $facts = $this->registrations->factsOf($key, $event, $input->now);
        if ($facts === null) {
            return [];
        }
        $current = $input->decisions[self::KIND] ?? null;

        if ($facts->status !== RegistrationStatus::Registered) {
            // Leaving closes the judgement; a waitlisted registration was never judged and gets no record.
            return $current !== null && $current->state !== self::OPEN
                ? [new Transition(self::OPEN, $input->now, Subject::registration($key))]
                : [];
        }

        $due = $facts->paymentDue();
        if ($due === null) {
            // No payment due (no days, or a request awaits an answer): not judged (D19); a fee it had goes with
            // the judgement back to `open`.
            return $current !== null && $current->state !== self::OPEN
                ? [new Transition(self::OPEN, $input->now, Subject::registration($key))]
                : [];
        }
        $confirmation = $input->decisions[ConfirmationRule::KIND] ?? null;
        $confirmedState = $confirmation?->state;
        $confirmedAt = $confirmation?->effectiveAt;
        $judged = fn (): string => $this->judgement->judge(
            $facts,
            $setting,
            $due,
            $input->now,
            $confirmedState,
            $confirmedAt
        );

        if ($current === null || $this->restoredSince($current->effectiveAt, $facts)) {
            return [$this->atDeadline($judged(), $key, $due)];
        }

        $deadlineChanged = $current->effectiveAt != $due;
        $rejudge = $input->settingsApplied && $deadlineChanged;

        return match ($current->state) {
            // `open` is "not yet due": once its own deadline passes it is judged, and a later deadline is
            // judged when it arrives. A tie to the earlier judged deadline keeps a plain event edit quiet.
            self::OPEN => $input->now >= $due ? [$this->atDeadline($judged(), $key, $due)] : [],
            self::LATE => $this->judgeLate(
                $facts,
                $setting,
                $current->effectiveAt,
                $due,
                $input,
                $judged,
                $key,
                $confirmedState,
                $confirmedAt
            ),
            self::ON_TIME => $this->judgement->isExempt($facts, $setting)
                ? [$this->atDeadline(self::EXEMPT, $key, $due)]
                : ($rejudge ? [$this->atDeadline($judged(), $key, $due)] : []),
            self::EXEMPT => $this->judgement->isExempt($facts, $setting)
                ? []
                : [$this->atDeadline($judged(), $key, $due)],
            default => [],
        };
    }

    /**
     * A `late` registration: exemption reverses it, a payment valued before the deadline it judged makes it on
     * time, and a money settings apply whose deadline differs judges again.
     *
     * @param callable(): string $judged
     * @return list<Transition>
     */
    private function judgeLate(
        RegistrationFacts $facts,
        LateFeeSetting $setting,
        \DateTimeImmutable $judgedDeadline,
        \DateTimeImmutable $due,
        DecisionInput $input,
        callable $judged,
        RegistrationKey $key,
        ?string $confirmedState,
        ?\DateTimeImmutable $confirmedAt,
    ): array {
        if ($this->judgement->isExempt($facts, $setting)) {
            return [$this->atDeadline(self::EXEMPT, $key, $due)];
        }
        if (
            $this->judgement->isOnTime(
                $facts,
                $setting,
                $judgedDeadline,
                $input->now,
                $confirmedState,
                $confirmedAt
            )
        ) {
            return [$this->atDeadline(self::ON_TIME, $key, $due)];
        }
        if ($input->settingsApplied && $judgedDeadline != $due) {
            return [$this->atDeadline($judged(), $key, $due)];
        }

        return [];
    }

    private function atDeadline(string $state, RegistrationKey $key, \DateTimeImmutable $due): Transition
    {
        return new Transition($state, $due, Subject::registration($key));
    }

    /** Whether the current decision belongs to a registration that has become `registered` again since it. */
    private function restoredSince(\DateTimeImmutable $judgedAt, RegistrationFacts $facts): bool
    {
        return $facts->registeredAt !== null && $judgedAt < $facts->registeredAt;
    }
}
