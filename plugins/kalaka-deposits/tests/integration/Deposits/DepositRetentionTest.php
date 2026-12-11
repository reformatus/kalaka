<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Deposits;

use Kalaka\Deposits\Retention\DepositRetention;
use Kalaka\Deposits\SetDeposit;
use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Pricing\Api\RetentionInput;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Tests\Integration\Pricing\PricingTestCase;

/** The `deposit` retention rule: the deposit is shared by the payers, the participant first; the stored amount is the cap. */
final class DepositRetentionTest extends PricingTestCase
{
    protected function huf(string $amount): Money
    {
        return Money::of($amount, Currency::HUF);
    }

    /**
     * @param array<string, Money> $kept
     * @return array<string, string>
     */
    private function texts(array $kept): array
    {
        return array_map(static fn (Money $money): string => $money->amount(), $kept);
    }

    /** @param array<string, Money> $paid */
    private function input(int $eventId, array $paid): RetentionInput
    {
        $event = (new Events())->find($eventId);
        self::assertNotNull($event);
        $facts = new RegistrationFacts(
            new RegistrationKey($eventId, '00A0'),
            RegistrationStatus::Withdrawn,
            null,
            $event,
            new \DateTimeImmutable('2026-11-27 10:00:00', new \DateTimeZone('UTC')),
        );

        return new RetentionInput($facts, Currency::HUF, $paid, null);
    }

    public function testTheRuleIsCalledDeposit(): void
    {
        self::assertSame('deposit', (new DepositRetention())->id());
    }

    public function testADepositBelowThePaymentsKeepsTheDeposit(): void
    {
        $kept = DepositRetention::cap([Payer::PARTICIPANT => $this->huf('30000')], $this->huf('10000'));

        self::assertSame([Payer::PARTICIPANT => $this->huf('10000')->amount()], $this->texts($kept));
    }

    public function testADepositAboveThePaymentsKeepsEverythingPaid(): void
    {
        $kept = DepositRetention::cap([Payer::PARTICIPANT => $this->huf('4000')], $this->huf('10000'));

        self::assertSame([Payer::PARTICIPANT => $this->huf('4000')->amount()], $this->texts($kept));
    }

    public function testADepositEqualToThePaymentsKeepsEverythingPaid(): void
    {
        $kept = DepositRetention::cap([Payer::PARTICIPANT => $this->huf('10000')], $this->huf('10000'));

        self::assertSame([Payer::PARTICIPANT => $this->huf('10000')->amount()], $this->texts($kept));
    }

    public function testTheParticipantIsCountedFirstWhateverTheKeyOrder(): void
    {
        $kept = DepositRetention::cap(
            ['church' => $this->huf('8000'), Payer::PARTICIPANT => $this->huf('6000')],
            $this->huf('10000'),
        );

        self::assertSame(
            [Payer::PARTICIPANT => $this->huf('6000')->amount(), 'church' => $this->huf('4000')->amount()],
            $this->texts($kept),
        );
    }

    public function testTheRestOfTheDepositGoesToTheOtherPayersInKeyOrder(): void
    {
        $kept = DepositRetention::cap(
            [
                'sponsor' => $this->huf('2000'),
                'church' => $this->huf('5000'),
                Payer::PARTICIPANT => $this->huf('1000'),
            ],
            $this->huf('6000'),
        );

        self::assertSame(
            [
                Payer::PARTICIPANT => $this->huf('1000')->amount(),
                'sponsor' => $this->huf('2000')->amount(),
                'church' => $this->huf('3000')->amount(),
            ],
            $this->texts($kept),
        );
    }

    public function testAPayerAfterTheDepositIsUsedUpIsLeftOut(): void
    {
        $kept = DepositRetention::cap(
            [Payer::PARTICIPANT => $this->huf('12000'), 'church' => $this->huf('5000')],
            $this->huf('10000'),
        );

        self::assertSame([Payer::PARTICIPANT => $this->huf('10000')->amount()], $this->texts($kept));
    }

    public function testNonPositivePaymentsAreSkipped(): void
    {
        $kept = DepositRetention::cap(
            [
                Payer::PARTICIPANT => $this->huf('0'),
                'church' => $this->huf('-3000'),
                'sponsor' => $this->huf('4000'),
            ],
            $this->huf('10000'),
        );

        self::assertSame(['sponsor' => $this->huf('4000')->amount()], $this->texts($kept));
    }

    public function testNoPaymentsKeepNothing(): void
    {
        self::assertSame([], DepositRetention::cap([], $this->huf('10000')));
    }

    public function testADepositWithDecimalsIsCountedExactly(): void
    {
        $kept = DepositRetention::cap(
            [Payer::PARTICIPANT => $this->huf('10000.30'), 'church' => $this->huf('5000')],
            $this->huf('10000.50'),
        );

        self::assertSame(
            [Payer::PARTICIPANT => $this->huf('10000.30')->amount(), 'church' => $this->huf('0.20')->amount()],
            $this->texts($kept),
        );
    }

    public function testAnEventWithoutADepositAmountKeepsNothing(): void
    {
        $kept = (new DepositRetention())->kept($this->input($this->event, [Payer::PARTICIPANT => $this->huf('30000')]));

        self::assertSame([], $kept);
    }

    public function testTheEventsStoredDepositIsTheCap(): void
    {
        $other = $this->anotherEvent();
        $this->runner->run(
            new SetDeposit(),
            ['event_id' => $this->event, 'amount' => '10000'],
            new CliActor(null)
        );
        $this->runner->run(
            new SetDeposit(),
            ['event_id' => $other, 'amount' => '1'],
            new CliActor(null)
        );

        $kept = (new DepositRetention())->kept($this->input($this->event, [Payer::PARTICIPANT => $this->huf('30000')]));

        self::assertSame([Payer::PARTICIPANT => $this->huf('10000')->amount()], $this->texts($kept));
    }

    public function testAProposedRemovalKeepsNothing(): void
    {
        $this->runner->run(
            new SetDeposit(),
            ['event_id' => $this->event, 'amount' => '10000'],
            new CliActor(null)
        );

        $kept = (new DepositRetention(null, true))->kept(
            $this->input($this->event, [Payer::PARTICIPANT => $this->huf('30000')])
        );

        self::assertSame([], $kept);
    }

    private function anotherEvent(): int
    {
        $stored = $this->inRun(
            fn (array $input, \Kalaka\Foundation\Api\UseCase\Context $context): \Kalaka\Events\EventRecord => (
                new \Kalaka\Events\EventRepository()
            )->upsert(new \Kalaka\Events\EventRecord('Másik tábor', currency: Currency::HUF), $context)
        );
        self::assertInstanceOf(\Kalaka\Events\EventRecord::class, $stored);

        return $stored->id;
    }
}
