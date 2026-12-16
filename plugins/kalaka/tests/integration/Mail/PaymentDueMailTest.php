<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Mail;

use Kalaka\Foundation\ObjectCache;
use Kalaka\Mail\Body\MailRenderer;
use Kalaka\Mail\Body\MailValues;
use Kalaka\Portal\Api\MailMoney;
use Kalaka\Portal\Api\StatusRead;
use Kalaka\Portal\StatusMarkup;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Requests;
use Kalaka\Tests\Integration\Registrations\TestRequestSource;

/**
 * The mail value `registration.payment_due` (N1800): the date the status page shows as the payment deadline,
 * and none wherever the page shows no deadline. [UNAPPROVED N1800]
 */
final class PaymentDueMailTest extends MailBodyTestCase
{
    private int $event;

    private int $seq = 0;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case and WP-CLI name this hook in snake case
    public function set_up(): void
    {
        parent::set_up();

        global $wpdb;
        $this->event = $this->published();
        $wpdb->update(
            $wpdb->prefix . 'kalaka_events',
            [
                'transfer_beneficiary' => 'Példa Egyesület',
                'transfer_account' => '11111111-22222222-33333333',
                'payment_due_days' => 7,
            ],
            ['id' => $this->event]
        );
        ObjectCache::clear();
    }

    public function testTheMailValueIsTheDateTheStatusPageShows(): void
    {
        $key = $this->key();
        $this->charge($key);

        self::assertStringContainsString('Fizetési határidő: 2026. december 7.', $this->page($key));
        self::assertSame('2026. december 7.', $this->mailValue($key));

        $view = (new StatusRead())->of($key);
        self::assertNotNull($view);
        self::assertSame('2026-12-07', $view->paymentDeadlineDay());
    }

    public function testNoDeadlineWithoutAPaymentDueNumber(): void
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['payment_due_days' => null], ['id' => $this->event]);
        ObjectCache::clear();
        $key = $this->key();
        $this->charge($key);

        self::assertStringNotContainsString('Fizetési határidő', $this->page($key));
        self::assertSame('', $this->mailValue($key));
    }

    public function testNoDeadlineWhileARequestAwaitsAnAnswer(): void
    {
        $key = $this->key();
        $this->charge($key);
        $this->fieldValue($key, 'support', 'church');
        $status = new StatusRead(registrations: new Registrations(requests: new Requests([new TestRequestSource()])));
        $values = new MailValues(money: new MailMoney($status));

        self::assertTrue($status->of($key)?->payment?->awaitsAnswer);
        self::assertStringNotContainsString(
            'Fizetési határidő',
            StatusMarkup::status($status->of($key), false)
        );
        self::assertNull($status->of($key)?->paymentDeadlineDay());
        self::assertTrue(
            $values->context($key, self::now(), paymentDue: true)->get(MailValues::PAYMENT_DUE)->isEmpty()
        );

        // Answered: the same page and the same key show the deadline again.
        $this->fieldValue($key, 'support_answer', 'approved');
        self::assertStringContainsString(
            'Fizetési határidő: 2026. december 7.',
            StatusMarkup::status($status->of($key), false)
        );
        self::assertSame(
            '2026. december 7.',
            $values->context($key, self::now(), paymentDue: true)->get(MailValues::PAYMENT_DUE)->text
        );
    }

    public function testNoDeadlineForAWaitlistedRegistration(): void
    {
        $key = $this->key(status: 'waitlisted');
        $this->charge($key);

        self::assertStringNotContainsString('Fizetési határidő', $this->page($key));
        self::assertSame('', $this->mailValue($key));
    }

    public function testNoDeadlineWhenNothingIsDue(): void
    {
        $key = $this->key();
        $this->charge($key);
        $this->payment($key, '60000');

        self::assertStringNotContainsString('Fizetési határidő', $this->page($key));
        self::assertSame('', $this->mailValue($key));
    }

    public function testNoDeadlineForAClosedEvent(): void
    {
        global $wpdb;
        $key = $this->key();
        $this->charge($key);
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['state' => 'unpublished'], ['id' => $this->event]);
        ObjectCache::clear();

        self::assertStringNotContainsString('Fizetési határidő', $this->page($key));
        self::assertSame('', $this->mailValue($key));
    }

    public function testTheOverdueDateIsStillTheDateThePageShows(): void
    {
        // Registered on 1 November, seven days due: the due day is 8 November, past at the mail's moment.
        $key = $this->key('2026-11-01 08:00:00');
        $this->charge($key);

        $view = (new StatusRead())->of($key);
        self::assertTrue($view?->payment?->overdue);
        self::assertStringContainsString('Lejárt a fizetési határidő.', $this->page($key));
        self::assertStringContainsString('Fizetési határidő: 2026. november 8.', $this->page($key));
        self::assertSame('2026. november 8.', $this->mailValue($key));
    }

    public function testNoDeadlineForAWithdrawnRegistrationWithAFeeStillDue(): void
    {
        $key = $this->key(status: 'withdrawn');
        $this->charge($key);

        $view = (new StatusRead())->of($key);
        self::assertTrue($view?->money->due?->isPositive());
        self::assertStringContainsString('Még fizetendő', $this->page($key));
        self::assertStringNotContainsString('Fizetési határidő', $this->page($key));
        self::assertSame('', $this->mailValue($key));
    }

    public function testNoDeadlineForARemovedRegistrationWithAFeeStillDue(): void
    {
        $key = $this->key(status: 'removed');
        $this->charge($key);

        $view = (new StatusRead())->of($key);
        self::assertTrue($view?->money->due?->isPositive());
        self::assertStringContainsString('Még fizetendő', $this->page($key));
        self::assertStringNotContainsString('Fizetési határidő', $this->page($key));
        self::assertSame('', $this->mailValue($key));
    }

    public function testNoDeadlineWhenOverpaid(): void
    {
        $key = $this->key();
        $this->charge($key);
        $this->payment($key, '90000');

        $view = (new StatusRead())->of($key);
        self::assertTrue($view?->money->overpaid?->isPositive());
        self::assertStringContainsString('Túlfizetés', $this->page($key));
        self::assertStringNotContainsString('Fizetési határidő', $this->page($key));
        self::assertSame('', $this->mailValue($key));
    }

    public function testNoDeadlineForAnArchivedEvent(): void
    {
        global $wpdb;
        $key = $this->key();
        $this->charge($key);
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['state' => 'archived'], ['id' => $this->event]);
        ObjectCache::clear();

        self::assertStringNotContainsString('Fizetési határidő', $this->page($key));
        self::assertSame('', $this->mailValue($key));
    }

    /**
     * The read is made only for a body that mentions the key: the page shows a deadline here, but a context built
     * without the flag carries none, and the same context with the flag carries the page's date.
     */
    public function testABodyWithoutTheKeyRunsNoStatusRead(): void
    {
        $key = $this->key();
        $this->charge($key);

        self::assertStringContainsString('Fizetési határidő: 2026. december 7.', $this->page($key));
        $values = new MailValues();
        self::assertTrue($values->context($key, self::now())->get(MailValues::PAYMENT_DUE)->isEmpty());
        self::assertSame(
            '2026. december 7.',
            $values->context($key, self::now(), paymentDue: true)->get(MailValues::PAYMENT_DUE)->text
        );
    }

    /** A condition reads the key too, so the body mentioning it only in a condition still sees the date. */
    public function testAConditionOnTheKeySeesTheDate(): void
    {
        $key = $this->key();
        $this->charge($key);
        $body = $this->document(
            $this->event,
            $this->branch(
                'if',
                $this->paragraph('A határidő december 7.'),
                [
                    'match' => 'all',
                    'items' => [[
                        'key' => MailValues::PAYMENT_DUE,
                        'operator' => 'equals',
                        'value' => '2026-12-07',
                    ]],
                ]
            ) . "\n" . $this->branch('else', $this->paragraph('Nincs határidő.'))
        );
        $this->switchOn($this->event, 'registered', $body);

        $html = (new MailRenderer())->render($this->event, 'registered', $key, self::now())->html;
        self::assertStringContainsString('A határidő december 7.', self::text($html));
        self::assertStringNotContainsString('Nincs határidő.', $html);
    }

    public function testALayoutMentioningTheKeyReadsTheDate(): void
    {
        $key = $this->key();
        $this->charge($key);
        $body = $this->document($this->event, $this->paragraph('Szia'));
        $this->setLayout($this->event, 'Határidő: {{registration.payment_due}}{{content}}');
        $this->switchOn($this->event, 'registered', $body);

        $html = (new MailRenderer())->render($this->event, 'registered', $key, self::now())->html;

        self::assertStringContainsString('Határidő: 2026. december 7.', self::text($html));
    }

    public function testTheDueDayIsTheSiteZonesDayNearMidnight(): void
    {
        // 23:30 UTC on 22 November is 00:30 on 23 November in Budapest: seven days due is 30 November.
        $key = $this->key('2026-11-22 23:30:00');
        $this->charge($key);

        self::assertSame(
            '2026-11-30 23:00:00',
            (new StatusRead())->of($key)?->payment?->paymentDue?->format('Y-m-d H:i:s')
        );
        self::assertStringContainsString('Fizetési határidő: 2026. november 30.', $this->page($key));
        self::assertSame('2026. november 30.', $this->mailValue($key));
    }

    /** The registration of the test event, `registered` at the UTC moment. */
    private function key(string $registeredAt = '2026-11-30 08:00:00', string $status = 'registered'): RegistrationKey
    {
        $key = $this->registration($this->event, '12A3', status: $status);
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'kalaka_registrations',
            ['registered_at' => $registeredAt],
            ['event_id' => $key->eventId, 'code' => $key->code]
        );
        ObjectCache::clear();

        return $key;
    }

    /** A charge line written behind the repositories, so the participant owes 60 000 Ft. */
    private function charge(RegistrationKey $key): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'kind' => 'charge',
            'payer' => 'participant',
            'amount' => '60000',
            'currency' => 'HUF',
            'source_type' => 'fee_component',
            'source_event_id' => null,
            'source_key' => 'fixed_price',
            'idempotency_key' => 'c' . ++$this->seq,
            'value_date' => null,
            'paid_at' => null,
            'recorded_at' => '2026-11-29 10:00:00',
            'method' => null,
            'correction' => 0,
        ]);
    }

    /** A payment of the amount, written behind the repositories. */
    private function payment(RegistrationKey $key, string $amount): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'kind' => 'manual_payment',
            'payer' => 'participant',
            'amount' => '-' . $amount,
            'currency' => 'HUF',
            'source_type' => 'wp_user',
            'source_event_id' => null,
            'source_key' => '1',
            'idempotency_key' => 'p' . ++$this->seq,
            'value_date' => '2026-11-29 23:00:00',
            'paid_at' => null,
            'recorded_at' => '2026-11-29 10:00:00',
            'method' => 'bank_transfer',
            'correction' => 0,
        ]);
    }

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

    /** The status page's markup for the registration. */
    private function page(RegistrationKey $key): string
    {
        return StatusMarkup::status((new StatusRead())->of($key), false);
    }

    /** The mail value's text, from a "registered" mail that places the key. */
    private function mailValue(RegistrationKey $key): string
    {
        $body = $this->document(
            $this->event,
            $this->paragraph('<span data-kalaka-value="registration.payment_due">x</span>')
        );
        $this->switchOn($this->event, 'registered', $body);

        return self::text((new MailRenderer())->render($this->event, 'registered', $key, self::now())->html);
    }

    /** The text of rendered HTML: tags dropped, whitespace and no-break spaces collapsed. */
    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', wp_strip_all_tags($html))));
    }
}
