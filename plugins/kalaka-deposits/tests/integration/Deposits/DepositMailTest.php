<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Deposits;

use Kalaka\Deposits\SetDeposit;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Mail\Body\MailRenderer;
use Kalaka\Mail\Body\MailValues;
use Kalaka\Portal\Api\MailMoney;
use Kalaka\Portal\Api\StatusRead;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\Requests;
use Kalaka\Tests\Integration\Mail\MailBodyTestCase;
use Kalaka\Tests\Integration\Registrations\TestRequestSource;

/**
 * AC9 and AC10 (D3, D8): the mail value `registration.amount_needed` is the missing deposit on an event with a
 * deposit and otherwise the participant's balance, and none where the page offers nothing; a deposit also removes
 * the confirmed registration's payment deadline from `registration.payment_due`.
 */
final class DepositMailTest extends MailBodyTestCase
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

    private function deposit(string $amount): void
    {
        $this->runner->run(
            new SetDeposit(),
            ['event_id' => $this->event, 'amount' => $amount],
            new CliActor(null)
        );
    }

    public function testTheAmountNeededIsTheMissingDeposit(): void
    {
        $this->deposit('10000');
        $key = $this->key();
        $this->charge($key, '20000');
        $this->payment($key, '4000');

        self::assertSame('6 000 Ft', $this->mailValue($key));
    }

    public function testWithoutADepositTheAmountNeededIsTheParticipantsBalance(): void
    {
        $key = $this->key();
        $this->charge($key, '20000');
        $this->payment($key, '4000');

        self::assertSame('16 000 Ft', $this->mailValue($key));
    }

    public function testThereIsNoAmountNeededWhenConfirmed(): void
    {
        $this->deposit('10000');
        $key = $this->key();
        $this->charge($key, '20000');
        $this->payment($key, '4000');
        $this->confirmed($key);

        self::assertSame('', $this->mailValue($key));
    }

    public function testThereIsNoAmountNeededWhenNotRegistered(): void
    {
        $this->deposit('10000');
        $key = $this->key('withdrawn');
        $this->charge($key, '20000');

        self::assertSame('', $this->mailValue($key));
    }

    public function testThereIsNoAmountNeededWhileAnAnswerIsAwaited(): void
    {
        global $wpdb;
        $this->deposit('10000');
        $key = $this->key();
        $this->charge($key, '20000');
        $wpdb->insert($wpdb->prefix . 'kalaka_field_values', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'field_key' => 'support',
            'version' => 1,
            'value' => 'church',
        ]);
        ObjectCache::clear();
        $status = new StatusRead(registrations: new Registrations(requests: new Requests([new TestRequestSource()])));
        $values = new MailValues(money: new MailMoney($status));

        self::assertTrue($status->of($key)?->payment?->awaitsAnswer);
        self::assertTrue(
            $values->context($key, self::now(), amountNeeded: true)->get(MailValues::AMOUNT_NEEDED)->isEmpty()
        );
    }

    public function testThereIsNoAmountNeededWhenTheEventIsNotOpen(): void
    {
        global $wpdb;
        $this->deposit('10000');
        $key = $this->key();
        $this->charge($key, '20000');
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['state' => 'unpublished'], ['id' => $this->event]);
        ObjectCache::clear();

        self::assertSame('', $this->mailValue($key));
    }

    public function testThereIsNoAmountNeededWhenNothingIsToPay(): void
    {
        $this->deposit('10000');
        $key = $this->key();
        $this->charge($key, '20000');
        $this->payment($key, '10000');

        self::assertSame('', $this->mailValue($key));
    }

    /**
     * [UNAPPROVED N2080 to N2083] `registration.paid_in_full` is not `amount_needed` emptiness: after the
     * deposit alone the registration is confirmed and `amount_needed` is none, yet it still owes the rest,
     * so it reads `no`; only the full payment reads `yes`.
     */
    public function testTheDepositAloneDoesNotReadAsPaidInFull(): void
    {
        $this->deposit('10000');
        $key = $this->key();
        $this->charge($key, '20000');
        $this->payment($key, '10000');
        $this->confirmed($key);
        $values = new MailValues();

        self::assertTrue($values->context($key, self::now(), amountNeeded: true)
            ->get(MailValues::AMOUNT_NEEDED)->isEmpty());
        self::assertSame(
            ['no'],
            $values->context($key, self::now(), paidInFull: true)->get(MailValues::PAID_IN_FULL)->data
        );

        $this->payment($key, '10000');

        self::assertSame(
            ['yes'],
            $values->context($key, self::now(), paidInFull: true)->get(MailValues::PAID_IN_FULL)->data
        );
        // A body that never mentions the key reads none for it and runs no status read.
        self::assertTrue($values->context($key, self::now())->get(MailValues::PAID_IN_FULL)->isEmpty());
    }

    public function testABodyWithoutTheKeyRunsNoStatusRead(): void
    {
        $this->deposit('10000');
        $key = $this->key();
        $this->charge($key, '20000');
        $this->payment($key, '4000');
        $values = new MailValues();

        self::assertTrue($values->context($key, self::now())->get(MailValues::AMOUNT_NEEDED)->isEmpty());
        self::assertSame(
            '6 000 Ft',
            str_replace("\u{00A0}", ' ', (string) $values->context($key, self::now(), amountNeeded: true)
                ->get(MailValues::AMOUNT_NEEDED)->text)
        );
    }

    public function testAConfirmedRegistrationHasNoPaymentDeadlineWithADeposit(): void
    {
        $this->deposit('10000');
        $key = $this->key();
        $this->charge($key, '20000');
        $this->payment($key, '4000');
        $this->confirmed($key);

        self::assertNull((new StatusRead())->of($key)?->paymentDeadlineDay());
        self::assertSame('', $this->mailValue($key, 'registration.payment_due'));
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

    /** A charge line written behind the repositories. */
    private function charge(RegistrationKey $key, string $amount): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'kind' => 'charge',
            'payer' => 'participant',
            'amount' => $amount,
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
        ObjectCache::clear();
    }

    /** A payment line written behind the repositories. */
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
        ObjectCache::clear();
    }

    private function confirmed(RegistrationKey $key): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_decisions', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'kind' => 'confirmation',
            'state' => 'confirmed',
            'effective_at' => '2026-11-29 10:00:00.000000',
            'recorded_at' => '2026-11-29 10:00:00.000000',
            'cause_type' => 'test',
            'cause_key' => '1',
            'actor_type' => 'system',
        ]);
        ObjectCache::clear();
    }

    /** The mail value's text, from a "registered" mail that places the key. */
    private function mailValue(RegistrationKey $key, string $keyName = 'registration.amount_needed'): string
    {
        $body = $this->document(
            $this->event,
            $this->paragraph('<span data-kalaka-value="' . $keyName . '">x</span>')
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
