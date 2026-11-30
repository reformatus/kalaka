<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Portal;

use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Ledger\Api\LineKind;
use Kalaka\Ledger\Api\PayerKind;
use Kalaka\Ledger\Api\PayerKindInput;
use Kalaka\Ledger\Api\PayerKindSource;
use Kalaka\Portal\Api\MailMoney;
use Kalaka\Portal\Api\StatusRead;
use Kalaka\Portal\MoneyWords;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\Requests;
use Kalaka\Tests\Integration\Payments\FakeProvider;
use Kalaka\Tests\Integration\Registrations\TestRequestSource;

/**
 * The transfer details while any payer owes, with one amount for each that does, on the page and in a mail; card
 * payment stays on the participant's balance.
 */
final class TransferAnyPayerTest extends PortalTestCase
{
    private const OWN = 'Összeg (te fizeted)';
    private const CONGREGATION = 'Összeg (Gyülekezet fizeti)';

    /** Whether this test has declared the payer kind and the provider (a test may set up two registrations). */
    private bool $declared = false;

    private function owing(string $code, string $own, string $congregation): RegistrationKey
    {
        $this->declare();
        $key = $this->stored($code);
        if ($own !== '0') {
            $this->charge($key, $own);
        }
        if ($congregation !== '0') {
            $this->charge($key, $congregation, 'congregation');
        }
        $this->activate($key);

        return $key;
    }

    private function declare(): void
    {
        if ($this->declared) {
            return;
        }
        $this->declared = true;
        $with = clone Contributions::current();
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

    /** @return list<array{string, string}> the amount rows: label, and the amount without trailing zeros */
    private function amounts(?StatusRead $read = null): array
    {
        $transfer = ($read ?? new StatusRead())->forActive()?->transfer;
        if ($transfer === null) {
            return [];
        }

        return array_map(
            static fn (array $row): array => [$row[0], rtrim(rtrim($row[1]->amount(), '0'), '.')],
            MoneyWords::transferAmounts($transfer)
        );
    }

    public function testBothOweAndEachHasItsOwnRowOnThePageAndInTheMail(): void
    {
        $key = $this->owing('12A3', '40000', '7500');

        self::assertSame([[self::OWN, '40000'], [self::CONGREGATION, '7500']], $this->amounts());
        $rows = 'Kedvezményezett Példa Egyesület Számlaszám 11111111-22222222-33333333 '
            . self::OWN . ' 40 000 Ft ' . self::CONGREGATION . ' 7 500 Ft Közlemény TAB27 12A3';
        foreach ([$this->transferBlock(), (new MailMoney())->transfer($key)] as $html) {
            $text = self::text(str_replace(['</th>', '</td>', '</p>'], ['</th> ', '</td> ', '</p> '], $html));
            self::assertSame('Az átutaláshoz szükséges adatok: ' . $rows, $text);
        }
    }

    public function testOnlyTheCongregationOwesSoTheBlockShowsItsRowAndNoCardPayment(): void
    {
        $key = $this->owing('12A3', '40000', '35000');
        $this->pay($key, '40000');

        self::assertSame([[self::CONGREGATION, '35000']], $this->amounts());
        self::assertStringContainsString(self::CONGREGATION, (new MailMoney())->transfer($key));
        // Online payment stays on the participant's lines.
        self::assertFalse((new StatusRead())->forActive()?->can->payCard);
        self::assertNull((new StatusRead())->payableNow($key));
    }

    public function testAParticipantWithNoLinesAtAllStillSeesTheCongregationsRow(): void
    {
        $key = $this->owing('12A3', '0', '35000');

        self::assertSame([[self::CONGREGATION, '35000']], $this->amounts());
        self::assertNotSame('', (new MailMoney())->transfer($key));
        self::assertNull((new StatusRead())->payableNow($key));
    }

    public function testAnOverpaymentOfOnePayerNeverLowersWhatAnotherOwes(): void
    {
        $key = $this->owing('12A3', '40000', '35000');
        $this->pay($key, '50000');

        self::assertSame([[self::CONGREGATION, '35000']], $this->amounts());

        $other = $this->owing('00A2', '40000', '10000');
        $paid = $this->line($other, LineKind::ManualPayment, '-15000', 'g1', '2026-12-02', payer: 'congregation');
        $this->record($paid);
        self::assertSame([['Összeg', '40000']], $this->amounts());
    }

    public function testOnlyTheParticipantOwesAndTheRowStaysAsItWas(): void
    {
        $this->owing('12A3', '40000', '0');
        self::assertSame([['Összeg', '40000']], $this->amounts());
    }

    public function testNothingOwedByAnyoneShowsNoBlock(): void
    {
        $key = $this->owing('12A3', '40000', '0');
        $this->pay($key, '40000');

        self::assertSame('', $this->transferBlock());
        self::assertSame('', (new MailMoney())->transfer($key));
    }

    public function testARequestAwaitingAnAnswerHidesTheCongregationsAmountToo(): void
    {
        global $wpdb;
        $key = $this->owing('12A3', '0', '35000');
        $wpdb->insert($wpdb->prefix . 'kalaka_field_values', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'field_key' => 'support',
            'version' => 1,
            'value' => 'church',
        ]);
        $read = new StatusRead(registrations: new Registrations(requests: new Requests([new TestRequestSource()])));

        self::assertTrue($read->forActive()?->payment?->awaitsAnswer);
        self::assertSame([], $this->amounts($read));
    }
}
