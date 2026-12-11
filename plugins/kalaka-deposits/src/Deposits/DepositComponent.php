<?php

declare(strict_types=1);

namespace Kalaka\Deposits;

use Kalaka\Deposits\Api\Deposits;
use Kalaka\Deposits\Retention\DepositRetention;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Pricing\Api\ConfigurableFeeComponent;
use Kalaka\Pricing\Api\ConfirmationThreshold;
use Kalaka\Pricing\Api\ConfirmationThresholdInput;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\ProposedComponentSettings;
use Kalaka\Pricing\Api\RetentionInput;
use Kalaka\Pricing\Api\RetentionRule;

/**
 * The deposit's fee component: the money settings file of `wp kalaka money-settings` carries the event's
 * deposit under the component ID `deposit`, and an apply saves it through `kalaka/set-deposit` and re-evaluates
 * every open registration (money.md, "Money settings apply"). It adds no fee line, and it sets the registration-
 * wide confirmation threshold and the retention rule that read the deposit (money.md, "Confirmation" and
 * "Withdrawal, removal and substitution"). It composes last (the extras stage) and returns nothing.
 *
 * The same instance is contributed as the fee component and as the retention rule. A proposed amount (a preview's
 * or an apply's settings, `ProposedDeposit::component()`) replaces the stored one everywhere; a proposed removal
 * (null) means no deposit, not a read of the stored row.
 */
final class DepositComponent implements ConfigurableFeeComponent, ConfirmationThreshold, RetentionRule
{
    public const ID = 'deposit';

    public function __construct(
        private readonly ?string $proposedAmount = null,
        private readonly bool $proposed = false,
        private readonly DepositSettingsRepository $settings = new DepositSettingsRepository(),
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function stage(): FeeStage
    {
        return FeeStage::Extras;
    }

    /** No fee line: the deposit sets the threshold, not a charge. */
    public function targets(FeeComponentInput $input): FeeTargets
    {
        return FeeTargets::none();
    }

    /**
     * The event's deposit as the payments every payer made together must reach; null with no deposit row, so
     * core's per-payer rule stands. Held to what the registration owes by `ConfirmationThresholds`.
     */
    public function threshold(ConfirmationThresholdInput $input): ?Money
    {
        $amount = $this->amountOf($input->facts->registration->eventId);

        return $amount === null ? null : Money::of($amount, $input->owed->currency());
    }

    /**
     * The deposit as the event's retention rule: min(paid, deposit), the participant counted first, the rest of the
     * deposit shared by the other payers in key order; no deposit row keeps nothing. A plain read.
     */
    public function kept(RetentionInput $input): array
    {
        return (new DepositRetention($this->proposedAmount, $this->proposed, $this->settings))->kept($input);
    }

    public function settingsToArray(int $eventId): array
    {
        return ['amount' => $this->storedAmountOf($eventId)];
    }

    public function settingsFromArray(int $eventId, array $settings): ProposedComponentSettings
    {
        if (array_keys($settings) !== ['amount']) {
            throw new InvalidInput();
        }
        $amount = $settings['amount'];
        if ($amount !== null && !is_string($amount)) {
            throw new InvalidInput();
        }

        return (new Deposits($this->settings))->propose($eventId, $amount);
    }

    /** The deposit to act on: the proposed one when this component holds proposed settings, else the stored one. */
    private function amountOf(int $eventId): ?string
    {
        return $this->proposed ? $this->proposedAmount : $this->storedAmountOf($eventId);
    }

    private function storedAmountOf(int $eventId): ?string
    {
        return $this->settings->find($eventId)?->amount;
    }
}
