<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Deposits;

use Kalaka\Deposits\Api\Deposits;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Pricing\Api\ManualConfirmations;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Pricing\Api\PreviewRow;
use Kalaka\Tests\Integration\Pricing\ConfirmationTestCase;
use Kalaka\Tests\Integration\Pricing\ShareComponent;

/**
 * AC1, AC2, AC3 and AC5 (money.md, "Confirmation"): with a deposit the payments of every payer together reach the
 * threshold, the threshold is held to what is owed, the preview counts the confirmations the proposed deposit
 * would cause and the apply makes exactly those, and raising or removing the deposit never unconfirms anyone.
 */
final class DepositConfirmationTest extends ConfirmationTestCase
{
    private ?Contributions $before = null;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function tear_down(): void
    {
        // The deposits suite has no ContributionsGuard: put the boot's contributions back, or the next test
        // would run without the plugin's component.
        if ($this->before !== null) {
            Contributions::record($this->before);
            $this->before = null;
        }
        parent::tear_down();
    }

    private function apply(?string $amount): void
    {
        $report = $this->settings->apply(
            $this->event,
            new ProposedMoneySettings(components: [(new Deposits())->propose($this->event, $amount)]),
            new CliActor(null)
        );
        self::assertSame([], $report->failed());
    }

    public function testAllPayersPaymentsTogetherReachTheDepositWhoeverMadeThem(): void
    {
        $this->useComponents(new ShareComponent('10000'));
        $this->setPrice('20000');
        $this->apply('10000');
        $anna = $this->register('00A0');

        $this->payOn($anna, '4000', '2026-11-20');
        self::assertSame('unconfirmed', $this->confirmationState($anna), 'Below the deposit.');

        $this->payOn($anna, '6000', '2026-11-25', 'congregation');

        self::assertSame(
            ['confirmed 2026-11-24 23:00:00 ledger_line'],
            $this->confirmations($anna),
            'The payments of both payers together reached the deposit, at the last value date.'
        );
    }

    public function testTheDepositAboveWhatIsOwedBecomesWhatIsOwed(): void
    {
        $this->setPrice('5000');
        $this->apply('10000');
        $anna = $this->register('00A0');

        $this->payOn($anna, '5000', '2026-11-20');

        self::assertSame('confirmed', $this->confirmationState($anna));
    }

    public function testAZeroFeeRegistrationWithADepositConfirmsAsToday(): void
    {
        $this->apply('10000');
        $anna = $this->register('00A0');

        self::assertCount(1, $this->confirmations($anna));
        self::assertSame('confirmed', $this->confirmationState($anna));
    }

    public function testThePreviewCountsTheConfirmationsTheProposedDepositCausesAndTheApplyMakesThem(): void
    {
        $this->setPrice('20000');
        $this->confirmedMailOn();
        $anna = $this->register('00A0');
        $this->payOn($anna, '10000', '2026-11-20');
        self::assertSame('unconfirmed', $this->confirmationState($anna));

        $proposed = new ProposedMoneySettings(components: [(new Deposits())->propose($this->event, '10000')]);
        $rows = $this->settings->preview($this->event, $proposed, new CliActor(null));
        $row = array_values(array_filter(
            $rows,
            static fn (PreviewRow $preview): bool => $preview->registration->code === '00A0'
        ))[0];
        self::assertTrue($row->confirms, 'The proposed deposit would confirm it.');
        self::assertTrue($row->mailed, 'And the confirmed mail would go.');
        self::assertSame([], $this->confirmations($anna), 'The preview writes nothing.');

        $this->apply('10000');

        self::assertSame('confirmed', $this->confirmationState($anna));
        self::assertCount(1, $this->confirmedRecordIds($anna));
        self::assertCount(1, $this->deliveryRows());
    }

    public function testTheUnconfirmWarningUsesTheSameDepositThreshold(): void
    {
        $this->setPrice('20000');
        $this->apply('10000');
        $anna = $this->register('00A0');
        $this->payOn($anna, '10000', '2026-11-20');
        self::assertSame('confirmed', $this->confirmationState($anna));

        self::assertSame(
            'payments',
            (new ManualConfirmations())->reconfirmsOnUnconfirm($anna, $this->utc('2026-12-01 08:00:00'))
        );
    }

    public function testRaisingOrRemovingTheDepositNeverUnconfirms(): void
    {
        $this->setPrice('20000');
        $this->apply('10000');
        $anna = $this->register('00A0');
        $this->payOn($anna, '10000', '2026-11-20');
        self::assertSame('confirmed', $this->confirmationState($anna));

        $this->apply('15000');
        self::assertSame('confirmed', $this->confirmationState($anna), 'A higher deposit changes nothing.');

        $this->apply(null);
        self::assertSame('confirmed', $this->confirmationState($anna), 'Removing it changes nothing either.');
        self::assertCount(1, $this->confirmations($anna));
    }

    public function testWithoutTheComponentTheFullAmountIsStillNeeded(): void
    {
        $this->withoutDepositComponent();
        $this->setPrice('10000');
        $anna = $this->register('00A0');
        $this->payOn($anna, '9999', '2026-11-20');
        self::assertSame('unconfirmed', $this->confirmationState($anna));

        $this->payOn($anna, '1', '2026-11-21');

        self::assertSame('confirmed', $this->confirmationState($anna));
    }

    public function testWithTheComponentButNoDepositRowTheFullAmountIsStillNeeded(): void
    {
        $this->setPrice('10000');
        $anna = $this->register('00A0');
        $this->payOn($anna, '9999', '2026-11-20');
        self::assertSame('unconfirmed', $this->confirmationState($anna));

        $this->payOn($anna, '1', '2026-11-21');

        self::assertSame('confirmed', $this->confirmationState($anna));
    }

    /** The plugin's component absent, as on a site where `kalaka-deposits` is inactive. */
    private function withoutDepositComponent(): void
    {
        $this->before = Contributions::current();
        $copy = clone $this->before;
        foreach (['feeComponents', 'retentionRules'] as $property) {
            $reflection = new \ReflectionProperty(Contributions::class, $property);
            /** @var array<string, mixed> $value */
            $value = $reflection->getValue($copy);
            unset($value['deposit']);
            $reflection->setValue($copy, $value);
        }
        Contributions::record($copy);
    }
}
