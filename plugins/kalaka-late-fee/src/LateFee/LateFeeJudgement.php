<?php

declare(strict_types=1);

namespace Kalaka\LateFee;

use Kalaka\Forms\Api\Facts;
use Kalaka\Foundation\Api\Decision\CurrentDecision;
use Kalaka\Foundation\Api\Decision\Decisions;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Pricing\Api\FeeComposition;
use Kalaka\Pricing\Api\ManualConfirmations;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * The late fee's one judgement (money.md, "Late fee"; D3, D4, D11, D14): exempt when the registration is
 * manually confirmed or its price tier is not listed; on time when a confirmation took effect before the
 * deadline, or the payments valued before the deadline reach confirmation's own check with the late charge left
 * out; late when the deadline has passed and neither holds; open before it. A staff registration is exempt by its
 * tier (D16: staff tiers are not listed), never by a core flag. It composes and reads, never writes.
 */
final class LateFeeJudgement
{
    /** The price ladder's declared field: the tier a registration chose (the ladder's `price_tier`). */
    public const TIER_FIELD = 'price_tier';

    public function __construct(
        private readonly FeeComposition $composition = new FeeComposition(),
        private readonly ConfirmationRule $confirmation = new ConfirmationRule(),
        private readonly ManualConfirmations $manual = new ManualConfirmations(),
        private readonly Decisions $decisions = new Decisions(),
    ) {
    }

    /** Whether a manual confirmation or an unlisted tier exempts the registration now. */
    public function isExempt(RegistrationFacts $facts, LateFeeSetting $setting): bool
    {
        return $this->manual->of($facts->registration) !== null
            || !$setting->paysTier(self::tierOf($facts));
    }

    /**
     * Enough money valued before the deadline, or a confirmation effective before it: confirmation's own check
     * with a cutoff at the deadline, on the composition with the caller's charge left out.
     */
    public function isOnTime(
        RegistrationFacts $facts,
        LateFeeSetting $setting,
        \DateTimeImmutable $deadline,
        \DateTimeImmutable $now,
        ?string $confirmationState = null,
        ?\DateTimeImmutable $confirmedAt = null,
    ): bool {
        if (
            $confirmationState === ConfirmationRule::CONFIRMED
            && $confirmedAt !== null
            && $confirmedAt <= $deadline
        ) {
            return true;
        }
        $composed = $this->composition->ofExcluding($facts->registration, $now, [LateFeeCaller::ID]);

        return $composed !== null && $this->confirmation->onTimeBy($composed, $deadline, $now);
    }

    /** The state a judgement makes now: exempt, on time, late once the deadline passed, else open. */
    public function judge(
        RegistrationFacts $facts,
        LateFeeSetting $setting,
        \DateTimeImmutable $due,
        \DateTimeImmutable $now,
        ?string $confirmationState = null,
        ?\DateTimeImmutable $confirmedAt = null,
    ): string {
        if ($this->isExempt($facts, $setting)) {
            return LateFeeRule::EXEMPT;
        }
        if ($this->isOnTime($facts, $setting, $due, $now, $confirmationState, $confirmedAt)) {
            return LateFeeRule::ON_TIME;
        }

        return $now >= $due ? LateFeeRule::LATE : LateFeeRule::OPEN;
    }

    /**
     * The dry run the money settings preview asks: whether the caller would add the charge now, by the same
     * judgement `LateFeeRule` makes. It writes nothing.
     */
    public function wouldCharge(RegistrationFacts $facts, LateFeeSetting $setting): bool
    {
        if ($facts->status !== RegistrationStatus::Registered) {
            return false;
        }
        if ($this->isExempt($facts, $setting)) {
            return false;
        }
        $due = $facts->paymentDue();
        if ($due === null) {
            return false;
        }
        $now = self::nowOf($facts);
        $confirmation = $this->decisions->currentOf($facts->registration)[ConfirmationRule::KIND] ?? null;
        if ($this->isOnTime($facts, $setting, $due, $now, self::stateOf($confirmation), $confirmation?->effectiveAt)) {
            return false;
        }

        return $now >= $due;
    }

    /** The moment of the read, from the facts the caller received. */
    private static function nowOf(RegistrationFacts $facts): \DateTimeImmutable
    {
        $value = $facts->get(Facts::NOW);
        if (!is_string($value->data)) {
            throw new \UnexpectedValueException('The registration facts carry no now.');
        }

        return new \DateTimeImmutable($value->data);
    }

    private static function stateOf(?CurrentDecision $decision): ?string
    {
        return $decision?->state;
    }

    private static function tierOf(RegistrationFacts $facts): ?string
    {
        if (!$facts->has(self::TIER_FIELD)) {
            return null;
        }
        $data = $facts->get(self::TIER_FIELD)->data;
        if (is_array($data)) {
            return isset($data[0]) && $data[0] !== '' ? $data[0] : null;
        }

        return is_string($data) && $data !== '' ? $data : null;
    }
}
