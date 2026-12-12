<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\LateFee;

use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Decision\Decisions;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Ledger\Api\LineKind;
use Kalaka\Ledger\Api\NewLine;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Pricing\SetManualConfirmation;
use Kalaka\Pricing\Unconfirm;
use Kalaka\Foundation\Decision\DecisionRules;
use Kalaka\Foundation\Evaluation\Evaluation;
use Kalaka\Foundation\ObjectCache;
use Kalaka\LateFee\Api\LateFee;
use Kalaka\LateFee\LateFeeRule;
use Kalaka\LateFee\SetLateFee;
use Kalaka\Pricing\Api\Confirmations;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Pricing\Api\FeeComponent;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Pricing\Api\MoneySettings;
use Kalaka\Pricing\Api\ProposedMoneySettings;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Tests\Integration\Extras\ExtrasTestCase;
use Kalaka\Tests\Integration\Foundation\TestClock;

/**
 * The base of the late fee tests: the extras test case (an event in HUF, the money phase with the contributed
 * components) with the late fee rule in the runner next to core's confirmation, helpers to set the event's payment
 * days, its extra charges and the late fee, and reads of the decision records and the lines.
 */
abstract class LateFeeTestCase extends ExtrasTestCase
{
    protected DecisionRules $rules;

    protected LateFee $lateFee;

    protected TestClock $clock;

    /** @var list<FeeComponent> the test components added on top of the contributed ones, kept across a clock move */
    protected array $more = [];

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function set_up(): void
    {
        parent::set_up();
        $this->lateFee = new LateFee();
    }

    protected function useComponents(FeeComponent ...$more): void
    {
        if ($more !== []) {
            $this->more = $more;
        }
        $components = new CoreFeeComponents($this->more);
        $money = new Materializer($components);
        $this->rules = new DecisionRules();
        $this->rules->add(new LateFeeRule(), false);
        $this->rules->add(new ConfirmationRule($money->composition(), $components), true);
        $this->clock = new TestClock($this->utc($this->now), true);
        $this->runner = new Runner(
            $this->clock,
            true,
            new Evaluation($this->rules, money: $money)
        );
        $this->settings = new MoneySettings(
            $this->runner,
            $components,
            confirmation: new ConfirmationRule($money->composition(), $components),
            confirmations: new Confirmations(new Decisions(rules: $this->rules))
        );
    }

    /** Moves the clock and rebuilds the runner and settings over the same components. */
    protected function moveTo(string $utc): void
    {
        $this->now = $utc;
        $this->useComponents();
    }

    /** The event's payment-due days (null: none). */
    protected function dueDays(?int $days): void
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['payment_due_days' => $days], ['id' => $this->event]);
        ObjectCache::clear();
    }

    /** Stores an extra charge row directly, as a consent charge (no field declares it). */
    protected function charge(
        string $key,
        string $amount = '5000',
        string $label = 'Késedelmi díj',
        bool $shareable = false,
        string $payer = 'participant',
    ): void {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_extras_charges', [
            'event_id' => $this->event,
            'charge_key' => $key,
            'position' => 0,
            'label' => $label,
            'amount' => $amount,
            'currency' => 'HUF',
            'shareable' => $shareable ? 1 : 0,
            'payer' => $payer,
            'version' => 1,
        ]);
        ObjectCache::clear();
    }

    /** Saves the late fee directly through its use case, without the apply's re-evaluation. */
    protected function setLateFee(?string $charge, ?array $tiers = null): void
    {
        $this->runner->run(
            new SetLateFee(),
            ['event_id' => $this->event, 'charge' => $charge, 'tiers' => $tiers],
            new CliActor(null)
        );
    }

    /** Saves the late fee through a money settings apply, which re-evaluates the open registrations. */
    protected function applyLateFee(?string $charge, ?array $tiers = null): void
    {
        $report = $this->settings->apply(
            $this->event,
            new ProposedMoneySettings(components: [
                $this->lateFee->propose($this->event, ['charge' => $charge, 'tiers' => $tiers]),
            ]),
            new CliActor(null)
        );
        self::assertSame([], $report->failed());
    }

    /** The latest `late_fee` record's state, or null. */
    protected function lateState(RegistrationKey $key): ?string
    {
        $records = $this->lateRecords($key);
        if ($records === []) {
            return null;
        }

        return explode(' ', $records[count($records) - 1])[0];
    }

    /**
     * The registration's `late_fee` records, oldest first, as "state effective-at".
     *
     * @return list<string>
     */
    protected function lateRecords(RegistrationKey $key): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT state, effective_at FROM %i'
            . " WHERE event_id = %d AND code = %s AND kind = 'late_fee' ORDER BY id",
            $wpdb->prefix . 'kalaka_decisions',
            $key->eventId,
            $key->code
        ), ARRAY_A);
        self::assertIsArray($rows);

        return array_map(
            static fn (array $row): string => $row['state'] . ' ' . substr((string) $row['effective_at'], 0, 19),
            $rows
        );
    }

    /** A manual payment with its value date, in a run that holds the registration. */
    protected function payOn(
        RegistrationKey $key,
        string $amount,
        string $day,
        string $payer = Payer::PARTICIPANT,
    ): void {
        $this->inRun(function (array $input, Context $context) use ($key, $amount, $day, $payer): void {
            $this->lockRegistrations($context, $key);
            $this->ledger->record(
                new NewLine(
                    $key,
                    LineKind::ManualPayment,
                    $payer,
                    $this->huf('-' . $amount),
                    new Subject('test_payment', null, 'p'),
                    'test:' . strtolower($key->code) . ':' . $day . ':' . $amount,
                    $day
                ),
                $context
            );
        });
    }

    protected function setFlag(RegistrationKey $key, string $reason = 'Teszt indok'): mixed
    {
        return $this->runner->run(
            new SetManualConfirmation(),
            ['event_id' => $key->eventId, 'code' => $key->code, 'reason' => $reason],
            new CliActor(null)
        );
    }

    protected function unconfirm(RegistrationKey $key, string $reason = 'Teszt visszavonás'): mixed
    {
        return $this->runner->run(
            new Unconfirm(),
            ['event_id' => $key->eventId, 'code' => $key->code, 'reason' => $reason],
            new CliActor(null)
        );
    }

    /** The registration's charge lines whose source is the caller, oldest first. */
    protected function lateLines(RegistrationKey $key): array
    {
        return array_values(array_filter(
            $this->charges($key),
            static fn (string $line): bool => str_starts_with($line, 'late_fee:')
        ));
    }

    /** The registration's charge lines whose source is core's extras, oldest first. */
    protected function extrasLines(RegistrationKey $key): array
    {
        return array_values(array_filter(
            $this->charges($key),
            static fn (string $line): bool => str_starts_with($line, 'extras:')
        ));
    }
}
