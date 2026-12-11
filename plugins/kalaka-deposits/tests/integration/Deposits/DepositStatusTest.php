<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Deposits;

use Kalaka\Deposits\SetDeposit;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Ledger\Api\PayerKind;
use Kalaka\Ledger\Api\PayerKindInput;
use Kalaka\Ledger\Api\PayerKindSource;
use Kalaka\Payments\Api\CardPayments;
use Kalaka\Payments\Api\PaymentProviders;
use Kalaka\Portal\Api\MailMoney;
use Kalaka\Portal\Api\StatusRead;
use Kalaka\Portal\MoneyWords;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\Requests;
use Kalaka\Tests\Integration\Payments\FakeProvider;
use Kalaka\Tests\Integration\Portal\PortalTestCase;
use Kalaka\Tests\Integration\Registrations\TestRequestSource;

/**
 * AC4, AC6, AC7, AC8 and AC10 (money.md, "Confirmation" and "Payments"): the missing deposit on the status page,
 * the two card buttons, the transfer block's two rows, the deposit deadline and "Fizetésre vár." paragraphs, and
 * today's page when no deposit applies.
 */
final class DepositStatusTest extends PortalTestCase
{
    private ?Contributions $before = null;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function tear_down(): void
    {
        if ($this->before !== null) {
            Contributions::record($this->before);
            $this->before = null;
        }
        parent::tear_down();
    }

    private static function plain(?Money $money): ?string
    {
        return $money === null ? null : rtrim(rtrim($money->amount(), '0'), '.');
    }

    private function deposit(string $amount): void
    {
        $this->runner->run(
            new SetDeposit(),
            ['event_id' => self::EVENT, 'amount' => $amount],
            new CliActor(null)
        );
    }

    /** A payment provider and a congregation payer kind, as the share would contribute them. */
    private function declare(): void
    {
        if ($this->before !== null) {
            return;
        }
        $this->before = Contributions::current();
        $with = clone $this->before;
        $with->payerKindSource(new class () implements PayerKindSource {
            public function kind(): PayerKind
            {
                return new PayerKind('congregation', 'Gyülekezet');
            }

            public function appliesTo(PayerKindInput $input): bool
            {
                return true;
            }
        });
        $with->paymentProvider(new FakeProvider());
        Contributions::record($with);
    }

    private function read(?StatusRead $read = null): \Kalaka\Portal\Api\RegistrationStatusView
    {
        $view = ($read ?? new StatusRead())->forActive();
        self::assertNotNull($view);

        return $view;
    }

    public function testTheMissingDepositIsTheThresholdMinusEveryPayersPayments(): void
    {
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->activate($key);

        self::assertSame('10000', self::plain($this->read()->depositMissing));
        self::assertTrue($this->read()->depositApplies);

        $this->pay($key, '4000');

        self::assertSame('6000', self::plain($this->read()->depositMissing));
    }

    public function testAnotherPayersPaymentCountsToo(): void
    {
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->charge($key, '10000', 'congregation');
        $this->record($this->line($key, \Kalaka\Ledger\Api\LineKind::ManualPayment, '-4000', 'p1', '2026-11-29'));
        $this->record($this->line(
            $key,
            \Kalaka\Ledger\Api\LineKind::ManualPayment,
            '-3000',
            'p2',
            '2026-11-29',
            payer: 'congregation'
        ));
        $this->activate($key);

        self::assertSame('3000', self::plain($this->read()->depositMissing));
    }

    public function testTheMissingDepositIsCappedAtTheParticipantsBalance(): void
    {
        $this->deposit('40000');
        $key = $this->stored('12A3');
        $this->charge($key, '5000');
        $this->charge($key, '45000', 'congregation');
        $this->activate($key);

        self::assertSame('5000', self::plain($this->read()->depositMissing));
    }

    public function testThereIsNoMissingDepositWhenTheRegistrationIsNotRegistered(): void
    {
        $this->deposit('10000');
        $key = $this->stored('12A3', \Kalaka\Registrations\Api\RegistrationStatus::Withdrawn);
        $this->charge($key, '20000');
        $this->activate($key);

        self::assertNull($this->read()->depositMissing);
        self::assertFalse($this->read()->depositApplies);
    }

    public function testThereIsNoMissingDepositOnTheWaitlistEvenWithACharge(): void
    {
        $this->deposit('10000');
        $key = $this->stored('12A3', \Kalaka\Registrations\Api\RegistrationStatus::Waitlisted);
        $this->charge($key, '20000');
        $this->activate($key);

        self::assertNull($this->read()->depositMissing);
        self::assertNull((new MailMoney())->amountNeeded($key));
    }

    public function testThereIsNoMissingDepositWhenConfirmed(): void
    {
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->decide($key, 'confirmation', 'confirmed');
        $this->activate($key);

        self::assertNull($this->read()->depositMissing);
        self::assertTrue($this->read()->depositApplies);
    }

    public function testThereIsNoMissingDepositWhileAnAnswerIsAwaited(): void
    {
        global $wpdb;
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $wpdb->insert($wpdb->prefix . 'kalaka_field_values', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'field_key' => 'support',
            'version' => 1,
            'value' => 'church',
        ]);
        $this->activate($key);
        $read = new StatusRead(registrations: new Registrations(requests: new Requests([new TestRequestSource()])));

        self::assertTrue($this->read($read)->payment?->awaitsAnswer);
        self::assertNull($this->read($read)->depositMissing);
    }

    public function testThereIsNoMissingDepositWhenTheEventIsNotOpen(): void
    {
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->activate($key);
        $this->event(['state' => 'unpublished']);

        self::assertNull($this->read()->depositMissing);
        self::assertFalse($this->read()->depositApplies);
    }

    public function testWithNoDepositRowEverythingBehavesAsToday(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->pay($key, '4000');
        $this->activate($key);

        $view = $this->read();
        self::assertFalse($view->depositApplies);
        self::assertNull($view->depositMissing);

        $block = $this->statusBlock();
        self::assertStringContainsString('Fizetési határidő:', $block);
        self::assertStringNotContainsString('A jelentkezésed a foglaló befizetésével', $block);
        self::assertStringContainsString('Összeg', $this->transferBlock());
        self::assertStringNotContainsString('Foglaló', $this->transferBlock());
        self::assertSame('16000', self::plain((new MailMoney())->amountNeeded($key)));
    }

    public function testWithTheComponentAbsentEverythingBehavesAsToday(): void
    {
        $this->deposit('10000');
        $this->withoutDepositComponent();
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->pay($key, '4000');
        $this->activate($key);

        $view = $this->read();
        self::assertFalse($view->depositApplies);
        self::assertNull($view->depositMissing);
        self::assertStringContainsString('Fizetési határidő:', $this->statusBlock());
    }

    public function testThePageShowsTheDepositWordingWhileTheDepositIsMissing(): void
    {
        $this->declare();
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->pay($key, '4000');
        $this->activate($key);

        $block = $this->statusBlock();

        self::assertStringContainsString('Fizetésre vár.', $block);
        self::assertStringContainsString('A jelentkezésed a foglaló befizetésével válik véglegessé.', $block);
        self::assertStringContainsString('Foglaló befizetési határideje:', $block);
        self::assertStringNotContainsString('Fizetési határidő:', $block);
    }

    public function testTheCardOffersTheDepositAndTheWholeAmount(): void
    {
        $this->declare();
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->pay($key, '4000');
        $this->activate($key);

        $view = $this->read();
        self::assertSame('6000', self::plain($view->cardAmounts?->advance));

        $block = $this->statusBlock();
        self::assertSame(2, substr_count($block, 'class="kalaka-pay-card"'));
        self::assertStringContainsString('name="amount" value="6000.00000000"', $block);
        self::assertStringContainsString(
            'Foglaló befizetése bankkártyával (6 000 Ft)',
            str_replace("\u{00A0}", ' ', $block)
        );
        self::assertStringContainsString(
            'Teljes összeg befizetése bankkártyával (16 000 Ft)',
            str_replace("\u{00A0}", ' ', $block)
        );
    }

    /** The amount the deposit button posts is one a card payment accepts, and what it asks the provider for. */
    public function testTheDepositButtonsAmountStartsAPaymentOfExactlyThat(): void
    {
        $this->declare();
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->pay($key, '4000');
        $this->activate($key);
        $provider = (new PaymentProviders())->active();
        self::assertInstanceOf(FakeProvider::class, $provider);

        (new CardPayments())->start($key, null, $this->read()->cardAmounts?->advance?->amount());

        self::assertSame('6000', self::plain($provider->requests[0]->lines[0]->amount));
    }

    /** A balance with a fraction is rounded up as the whole amount is, so only one button shows. */
    public function testABalanceWithAFractionIsOfferedAsAPayableAmount(): void
    {
        $this->declare();
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '5000.50');
        $this->activate($key);

        self::assertSame('5001', self::plain($this->read()->depositMissing));
        self::assertNull($this->read()->cardAmounts?->advance);
        self::assertSame('5001', self::plain((new MailMoney())->amountNeeded($key)));
    }

    public function testTheCardButtonStaysAsTodayWithoutADeposit(): void
    {
        $this->declare();
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->activate($key);

        $block = $this->statusBlock();
        self::assertSame(1, substr_count($block, 'class="kalaka-pay-card"'));
        self::assertStringContainsString('Fizetés bankkártyával', $block);
        self::assertStringNotContainsString('name="amount"', $block);
    }

    public function testTheTransferBlockShowsTheDepositAndTheWholeBalanceOnThePageAndInTheMail(): void
    {
        $this->declare();
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->charge($key, '7500', 'congregation');
        $this->pay($key, '4000');
        $this->activate($key);

        $transfer = $this->read()->transfer;
        self::assertNotNull($transfer);
        self::assertSame(
            [
                ['Foglaló (te fizeted)', '6000'],
                ['Teljes összeg (te fizeted)', '16000'],
                ['Összeg (Gyülekezet fizeti)', '7500'],
            ],
            array_map(
                static fn (array $row): array => [$row[0], rtrim(rtrim($row[1]->amount(), '0'), '.')],
                MoneyWords::transferAmounts($transfer)
            )
        );
        foreach ([$this->transferBlock(), (new MailMoney())->transfer($key)] as $html) {
            $text = str_replace("\u{00A0}", ' ', $html);
            self::assertStringContainsString('Foglaló (te fizeted)', $text);
            self::assertStringContainsString('Teljes összeg (te fizeted)', $text);
            self::assertStringContainsString('6 000 Ft', $text);
            self::assertStringContainsString('16 000 Ft', $text);
            self::assertStringContainsString('Összeg (Gyülekezet fizeti)', $text);
        }
    }

    public function testTheParticipantAloneGetsThePlainDepositRows(): void
    {
        $this->declare();
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->pay($key, '4000');
        $this->activate($key);

        self::assertSame(
            [['Foglaló', '6000'], ['Teljes összeg', '16000']],
            array_map(
                static fn (array $row): array => [$row[0], rtrim(rtrim($row[1]->amount(), '0'), '.')],
                MoneyWords::transferAmounts($this->read()->transfer)
            )
        );
        self::assertStringContainsString('Foglaló', $this->transferBlock());
    }

    public function testAConfirmedRegistrationHasNoDeadlineLineWithADeposit(): void
    {
        $this->deposit('10000');
        $key = $this->stored('12A3');
        $this->charge($key, '20000');
        $this->decide($key, 'confirmation', 'confirmed');
        $this->activate($key);

        self::assertNull($this->read()->paymentDeadlineDay());
        self::assertStringNotContainsString('Fizetési határidő', $this->statusBlock());
        self::assertStringNotContainsString('Foglaló befizetési határideje', $this->statusBlock());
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
