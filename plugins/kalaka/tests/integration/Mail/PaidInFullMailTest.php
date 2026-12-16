<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Mail;

use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Ledger\Api\PayerKind;
use Kalaka\Ledger\Api\PayerKindInput;
use Kalaka\Ledger\Api\PayerKindSource;
use Kalaka\Mail\Body\MailRenderer;
use Kalaka\Mail\Body\MailValues;
use Kalaka\Portal\Api\MailMoney;
use Kalaka\Portal\Api\StatusRead;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Tests\Integration\Registrations\TestRequestSource;

/**
 * The mail value `registration.paid_in_full` (N2080 to N2083): a yes/no choice with no display text, the
 * status page's last money row across every payer's table, or none where the page shows no money table.
 */
final class PaidInFullMailTest extends MailBodyTestCase
{
    private int $event;

    private int $seq = 0;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function set_up(): void
    {
        parent::set_up();

        global $wpdb;
        $this->event = $this->published();
        $wpdb->update(
            $wpdb->prefix . 'kalaka_events',
            ['payment_due_days' => 7],
            ['id' => $this->event]
        );
        ObjectCache::clear();
    }

    public function testNothingPaidReadsNo(): void
    {
        $key = $this->key();
        $this->charge($key, '60000');

        self::assertSame(['no'], $this->paidInFull($key));
    }

    public function testPartPaidReadsNo(): void
    {
        $key = $this->key();
        $this->charge($key, '60000');
        $this->payment($key, '4000');

        self::assertSame(['no'], $this->paidInFull($key));
    }

    public function testFullyPaidReadsYes(): void
    {
        $key = $this->key();
        $this->charge($key, '60000');
        $this->payment($key, '60000');

        self::assertSame(['yes'], $this->paidInFull($key));
        // The choice carries no display text, like `registration.from_waitlist`.
        self::assertSame(
            '',
            (new MailValues())->context($key, self::now(), paidInFull: true)
                ->get(MailValues::PAID_IN_FULL)->text
        );
    }

    public function testOverpaidReadsYes(): void
    {
        $key = $this->key();
        $this->charge($key, '60000');
        $this->payment($key, '90000');

        self::assertSame(['yes'], $this->paidInFull($key));
        self::assertTrue((new StatusRead())->of($key)?->money->overpaid !== null);
    }

    public function testARefundBackToOwingReadsNo(): void
    {
        $key = $this->key();
        $this->charge($key, '60000');
        $this->payment($key, '60000');
        self::assertSame(['yes'], $this->paidInFull($key));

        $this->refund($key, '10000');

        self::assertSame(['no'], $this->paidInFull($key));
    }

    public function testNoChargesAtAllReadsYes(): void
    {
        $key = $this->key();

        self::assertSame(['yes'], $this->paidInFull($key));
    }

    public function testAWaitlistedRegistrationReadsNone(): void
    {
        $key = $this->key(status: 'waitlisted');
        $this->charge($key, '60000');
        $values = new MailValues();

        self::assertFalse((new StatusRead())->of($key)?->showsMoney());
        self::assertTrue(
            $values->context($key, self::now(), paidInFull: true)->get(MailValues::PAID_IN_FULL)->isEmpty()
        );
        self::assertNull((new MailMoney())->paidInFull($key));
    }

    /**
     * Owner ruling 2026-12-16 (#419): the status page shows no money table while a request awaits an answer,
     * but the mail side is unchanged — `registration.paid_in_full` still reads yes/no from the tables, through
     * the mail's own rule (`showsMoneyInMail()`), not the page's. Page and mail differ here on purpose.
     */
    public function testWhileARequestAwaitsAnAnswerItStillReadsYesOrNo(): void
    {
        $this->contributeRequestSource();
        $key = $this->key();
        $this->charge($key, '60000');
        $this->fieldValue($key, 'support', 'church');

        $view = (new StatusRead())->of($key);
        self::assertTrue($view?->payment?->awaitsAnswer);
        self::assertFalse($view?->showsMoney(), 'the page hides the money table while awaiting (#419)');
        self::assertTrue($view?->showsMoneyInMail(), 'the mail keeps its own rule');

        self::assertSame(['no'], $this->paidInFull($key));
        self::assertFalse((new MailMoney())->paidInFull($key));

        $this->payment($key, '60000');

        self::assertSame(['yes'], $this->paidInFull($key));
        self::assertTrue((new MailMoney())->paidInFull($key));
    }

    /** Contributes the test request source for this test only; the contributions guard restores them afterwards. */
    private function contributeRequestSource(): void
    {
        $with = clone Contributions::current();
        $with->requestSource(new TestRequestSource());
        Contributions::record($with);
    }

    /** A field value, written behind the repositories. */
    private function fieldValue(RegistrationKey $key, string $field, string $value): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_field_values', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'field_key' => $field,
            'version' => 1,
            'value' => $value,
        ]);
        ObjectCache::clear();
    }

    public function testAWithdrawnRegistrationReadsFromItsMoneyTable(): void
    {
        $key = $this->key(status: 'withdrawn');
        $this->charge($key, '60000');

        // Its page keeps the money table, so the value reads the table: still owing, then settled.
        self::assertTrue((new StatusRead())->of($key)?->showsMoney());
        self::assertSame(['no'], $this->paidInFull($key));

        $this->payment($key, '60000');

        self::assertSame(['yes'], $this->paidInFull($key));
    }

    public function testARemovedRegistrationReadsFromItsMoneyTable(): void
    {
        $key = $this->key(status: 'removed');
        $this->charge($key, '60000');
        $this->payment($key, '60000');

        self::assertSame(['yes'], $this->paidInFull($key));
    }

    public function testAnotherPayerStillOwingReadsNoEvenWhenTheParticipantSettled(): void
    {
        $this->declareKind('congregation', 'Gyülekezet');
        $key = $this->key();
        $this->charge($key, '40000', 'participant');
        $this->charge($key, '20000', 'congregation');
        $this->payment($key, '40000', 'participant');

        self::assertSame(['no'], $this->paidInFull($key));

        $this->payment($key, '20000', 'congregation');

        self::assertSame(['yes'], $this->paidInFull($key));
    }

    public function testABodyWithoutTheKeyRunsNoStatusRead(): void
    {
        $key = $this->key();
        $this->charge($key, '60000');
        $this->payment($key, '60000');
        $values = new MailValues();

        // Without the flag the key is none: no status read ran for it.
        self::assertTrue($values->context($key, self::now())->get(MailValues::PAID_IN_FULL)->isEmpty());
        self::assertSame(
            ['yes'],
            $values->context($key, self::now(), paidInFull: true)->get(MailValues::PAID_IN_FULL)->data
        );
    }

    public function testTheKeyIsDeclaredAsAChoice(): void
    {
        self::assertSame('registration.paid_in_full', MailValues::PAID_IN_FULL);
        self::assertSame(
            \Kalaka\Forms\Api\ValueType::Choice,
            (new MailValues())->types($this->event)[MailValues::PAID_IN_FULL]
        );
    }

    /** The optional part of the "payment recorded" mail shows only when the key is `yes`. */
    public function testAConditionInThePaymentRecordedMailReadsTheValue(): void
    {
        $key = $this->key();
        $this->charge($key, '60000');
        $line = $this->payment($key, '40000');
        $condition = [
            'match' => 'all',
            'items' => [[
                'key' => MailValues::PAID_IN_FULL,
                'operator' => 'equals',
                'value' => 'yes',
            ]],
        ];
        $body = $this->document(
            $this->event,
            $this->branch('if', $this->paragraph('Minden ki van fizetve.'), $condition)
            . "\n" . $this->branch('else', $this->paragraph('Még fizetendő.'))
        );
        $this->switchOn($this->event, 'payment_recorded', $body);

        $html = (new MailRenderer())->render($this->event, 'payment_recorded', $key, self::now(), $line)->html;
        self::assertStringContainsString('Még fizetendő.', self::text($html));
        self::assertStringNotContainsString('Minden ki van fizetve.', $html);

        $line = $this->payment($key, '20000');
        $html = (new MailRenderer())->render($this->event, 'payment_recorded', $key, self::now(), $line)->html;
        self::assertStringContainsString('Minden ki van fizetve.', self::text($html));
        self::assertStringNotContainsString('Még fizetendő.', $html);
    }

    /** @return list<string> */
    private function paidInFull(RegistrationKey $key): array
    {
        $value = (new MailValues())->context($key, self::now(), paidInFull: true)
            ->get(MailValues::PAID_IN_FULL);

        return is_array($value->data) ? $value->data : [];
    }

    /** Declares one payer kind for this test only; the contributions guard restores them afterwards. */
    private function declareKind(string $id, string $label): void
    {
        $with = clone Contributions::current();
        $with->payerKindSource(new class ($id, $label) implements PayerKindSource {
            public function __construct(private readonly string $id, private readonly string $label)
            {
            }

            public function kind(): PayerKind
            {
                return new PayerKind($this->id, $this->label);
            }

            public function appliesTo(PayerKindInput $input): bool
            {
                return true;
            }
        });
        Contributions::record($with);
    }

    /** The registration of the test event, `registered` at the UTC moment. */
    private function key(string $status = 'registered'): RegistrationKey
    {
        $key = $this->registration($this->event, '12A3', status: $status);
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'kalaka_registrations',
            ['registered_at' => '2026-11-30 08:00:00'],
            ['event_id' => $key->eventId, 'code' => $key->code]
        );
        ObjectCache::clear();

        return $key;
    }

    /** A charge line written behind the repositories, for one payer. */
    private function charge(RegistrationKey $key, string $amount, string $payer = 'participant'): void
    {
        $this->line($key, 'charge', $amount, $payer);
    }

    /** A payment line written behind the repositories; returns its ID. */
    private function payment(RegistrationKey $key, string $amount, string $payer = 'participant'): int
    {
        return $this->line($key, 'manual_payment', '-' . $amount, $payer, 'bank_transfer');
    }

    /** A refund line written behind the repositories. */
    private function refund(RegistrationKey $key, string $amount): void
    {
        $this->line($key, 'manual_refund', $amount, 'participant', 'cash');
    }

    private function line(
        RegistrationKey $key,
        string $kind,
        string $amount,
        string $payer,
        ?string $method = null,
    ): int {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'kind' => $kind,
            'payer' => $payer,
            'amount' => $amount,
            'currency' => 'HUF',
            'source_type' => $kind === 'charge' ? 'fee_component' : 'wp_user',
            'source_event_id' => null,
            'source_key' => $kind === 'charge' ? 'fixed_price' : '1',
            'idempotency_key' => 'p' . ++$this->seq,
            'value_date' => $kind === 'charge' ? null : '2026-11-29 23:00:00',
            'paid_at' => null,
            'recorded_at' => '2026-11-29 10:00:00',
            'method' => $method,
            'correction' => 0,
        ]);
        ObjectCache::clear();

        return (int) $wpdb->insert_id;
    }

    /** The text of rendered HTML: tags dropped, whitespace and no-break spaces collapsed. */
    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', wp_strip_all_tags($html))));
    }
}
