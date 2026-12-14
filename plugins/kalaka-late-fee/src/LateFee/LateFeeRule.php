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
use Kalaka\Pricing\Api\FeeComponentFailed;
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

    /**
     * A composition failure inside the judgement is the money phase's to report: the rule returns no transition,
     * the money phase runs next, raises its own `money/<id>` error (with a `FeeRefusal`'s text) and the act rolls
     * back. It must not surface here as a `decisions/late_fee` failure.
     *
     * @return list<Transition>
     */
    public function decide(DecisionInput $input): array
    {
        try {
            return $this->decideOrFail($input);
        } catch (FeeComponentFailed) {
            return [];
        }
    }

    /** @return list<Transition> */
    private function decideOrFail(DecisionInput $input): array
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
        $confirmedCause = $confirmation?->cause->type;
        $judged = fn (\DateTimeImmutable $deadline): string => $this->judgement->judge(
            $facts,
            $setting,
            $deadline,
            $input->now,
            $confirmedState,
            $confirmedAt,
            $confirmedCause
        );

        if ($current === null || $this->restoredSince($current->effectiveAt, $facts)) {
            return [$this->atDeadline($judged($due), $key, $due)];
        }

        $recorded = $current->effectiveAt;
        $deadlineChanged = !self::sameInstant($recorded, $due);
        $rejudge = $input->settingsApplied && $deadlineChanged;

        return match ($current->state) {
            // `open` is "not yet due". Exemption reads at once (D4); only an apply may move its deadline;
            // otherwise it is judged when the later of the recorded and current deadlines passes, at that
            // later deadline, so a shortened event setting alone charges nothing at the shortened due while
            // a later due from a changed answer is judged at that later due.
            self::OPEN => $this->judgeOpen($facts, $setting, $recorded, $due, $input, $judged, $key),
            self::LATE => $this->judgeLate(
                $facts,
                $setting,
                $recorded,
                $due,
                $input,
                $judged,
                $key,
                $confirmedState,
                $confirmedAt,
                $confirmedCause
            ),
            self::ON_TIME => $this->judgement->isExempt($facts, $setting)
                ? [$this->atDeadline(self::EXEMPT, $key, $recorded)]
                : ($rejudge ? [$this->atDeadline($judged($due), $key, $due)] : []),
            self::EXEMPT => $this->judgement->isExempt($facts, $setting)
                ? []
                : [$this->atDeadline($judged($due), $key, $due)],
            default => [],
        };
    }

    /**
     * A `late` registration: exemption reverses it, a payment valued before the deadline it judged makes it on
     * time, and a money settings apply whose deadline differs judges again. An exemption or on-time found
     * against the judged deadline is stamped at that deadline, never at a moved current one.
     *
     * @param callable(\DateTimeImmutable): string $judged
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
        ?string $confirmedCause,
    ): array {
        if ($this->judgement->isExempt($facts, $setting)) {
            return [$this->atDeadline(self::EXEMPT, $key, $judgedDeadline)];
        }
        if (
            $this->judgement->isOnTime(
                $facts,
                $setting,
                $judgedDeadline,
                $input->now,
                $confirmedState,
                $confirmedAt,
                $confirmedCause
            )
        ) {
            return [$this->atDeadline(self::ON_TIME, $key, $judgedDeadline)];
        }
        if ($input->settingsApplied && !self::sameInstant($judgedDeadline, $due)) {
            return [$this->atDeadline($judged($due), $key, $due)];
        }

        return [];
    }

    /**
     * The `open` arm: exemption reads at once (D4); an apply whose deadline differs records the judgement at
     * the new due (the same state at a new effective time, which the evaluation now writes); otherwise a
     * registration is judged only once the later of its recorded and current deadlines has passed, at that
     * later deadline.
     *
     * @param callable(\DateTimeImmutable): string $judged
     * @return list<Transition>
     */
    private function judgeOpen(
        RegistrationFacts $facts,
        LateFeeSetting $setting,
        \DateTimeImmutable $recorded,
        \DateTimeImmutable $due,
        DecisionInput $input,
        callable $judged,
        RegistrationKey $key,
    ): array {
        if ($this->judgement->isExempt($facts, $setting)) {
            return [$this->atDeadline(self::EXEMPT, $key, $recorded)];
        }
        if ($input->settingsApplied && !self::sameInstant($recorded, $due)) {
            return [$this->atDeadline($judged($due), $key, $due)];
        }
        $latest = self::sameInstant($recorded, $due) ? $due : ($due > $recorded ? $due : $recorded);

        return $input->now >= $latest ? [$this->atDeadline($judged($latest), $key, $latest)] : [];
    }

    /** Whether two instants are the same at the stored precision (`datetime(6)`), as in the evaluation. */
    private static function sameInstant(\DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        $format = 'Y-m-d H:i:s.u';
        $utc = new \DateTimeZone('UTC');

        return $a->setTimezone($utc)->format($format) === $b->setTimezone($utc)->format($format);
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
