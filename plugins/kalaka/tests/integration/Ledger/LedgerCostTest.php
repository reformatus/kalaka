<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Ledger;

use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Ledger\Api\Ledger;
use Kalaka\Ledger\LedgerLineRepository;
use Kalaka\Ledger\PaymentNoteRepository;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Tests\Integration\Foundation\PerEventCostTestCase;

/** AC7: the ledger's statements stay inside their event and run one statement each. */
final class LedgerCostTest extends PerEventCostTestCase
{
    private function seedEvent(int $event): void
    {
        global $wpdb;

        $tuples = [];
        $args = [];
        foreach (['00A0' => 6, '00B0' => 4] as $code => $lines) {
            for ($number = 1; $number <= $lines; $number++) {
                $tuples[] = match ($number % 3) {
                    0 => "(%d, %s, 'charge', 'participant', 1000, 'HUF', 'fee_component', NULL, 'fixed_price', %s,"
                        . " NULL, NULL, '2026-11-30 08:00:00.000000')",
                    1 => "(%d, %s, 'manual_payment', 'participant', -1000, 'HUF', 'fee_component', NULL,"
                        . " 'fixed_price', %s,"
                        . " '2026-12-03', NULL, '2026-11-30 08:00:00.000000')",
                    default => "(%d, %s, 'payment', 'participant', -1000, 'HUF', 'fee_component', NULL,"
                        . " 'fixed_price', %s,"
                        . " NULL, '2026-12-01 10:00:00.000000', '2026-11-30 08:00:00.000000')",
                };
                array_push($args, $event, $code, 'line:' . $number);
            }
        }
        $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the placeholders are in the joined tuples; PHPCS cannot count the spread arguments
            $wpdb->prepare(
                "INSERT INTO %i (event_id, code, kind, payer, amount, currency, source_type, source_event_id,"
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the joined tuples are constant strings with placeholders
                . ' source_key, idempotency_key, value_date, paid_at, recorded_at) VALUES ' . implode(', ', $tuples),
                $wpdb->prefix . 'kalaka_ledger_lines',
                ...$args
            )
        );
    }

    public function testTheBalancesStayInsideTheirEvent(): void
    {
        $this->assertPerEventCost(
            fn (int $event) => $this->seedEvent($event),
            fn (int $event) => (new Ledger())->balancesOf(new RegistrationKey($event, '00A0'))
        );
    }

    public function testThePaymentFactsStayInsideTheirEvent(): void
    {
        wp_timezone(); // WordPress loads its options once; that read is not the ledger's
        $this->assertPerEventCost(
            fn (int $event) => $this->seedEvent($event),
            fn (int $event) => (new Ledger())->paymentFactsOf(new RegistrationKey($event, '00A0'))
        );
    }

    public function testTheStatementStaysInsideItsEvent(): void
    {
        wp_timezone(); // WordPress loads its options once; that read is not the ledger's
        $this->assertPerEventCost(
            fn (int $event) => $this->seedEvent($event),
            fn (int $event) => (new Ledger())->statementOf(
                new RegistrationKey($event, '00A0'),
                'participant',
                Currency::HUF
            )
        );
    }

    public function testTheChargeTotalsStayInsideTheirEvent(): void
    {
        $this->assertPerEventCost(
            fn (int $event) => $this->seedEvent($event),
            fn (int $event) => (new Ledger())->chargeTotalsOf(new RegistrationKey($event, '00A0'))
        );
    }

    public function testTheEventWideChargedComponentsStayInsideTheirEvent(): void
    {
        $this->assertPerEventCost(
            fn (int $event) => $this->seedEvent($event),
            fn (int $event) => (new Ledger())->chargedComponentIdsOf($event, 'fee_component')
        );
    }

    public function testTheLookupByKeyStaysInsideItsEvent(): void
    {
        $this->assertPerEventCost(
            fn (int $event) => $this->seedEvent($event),
            fn (int $event) => (new LedgerLineRepository())->findByKey(new RegistrationKey($event, '00A0'), 'line:2')
        );
    }

    public function testEachReadRunsOneStatement(): void
    {
        $this->seedEvent(1);
        $ledger = new Ledger();
        $registration = new RegistrationKey(1, '00A0');

        wp_timezone(); // WordPress loads its options once; that read is not the ledger's

        self::assertCount(1, $this->selectsDuring(fn () => $ledger->balancesOf($registration)));
        self::assertCount(1, $this->selectsDuring(fn () => $ledger->paymentFactsOf($registration)));
        self::assertCount(1, $this->selectsDuring(fn () => $ledger->chargeTotalsOf($registration)));
        self::assertCount(1, $this->selectsDuring(fn () => $ledger->chargedComponentIdsOf(1, 'fee_component')));
    }

    /** @return list<string> */
    private function selectsDuring(\Closure $work): array
    {
        $statements = [];
        $capture = static function (string $sql) use (&$statements): string {
            if (preg_match('/^\s*SELECT\b/i', $sql) === 1) {
                $statements[] = $sql;
            }

            return $sql;
        };
        add_filter('query', $capture);
        try {
            $work();
        } finally {
            remove_filter('query', $capture);
        }

        return $statements;
    }

    public function testTheEntriesStayInsideTheirEvent(): void
    {
        $this->assertPerEventCost(
            function (int $event): void {
                global $wpdb;
                $this->seedEvent($event);
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO %i (event_id, line_id, code, version, note)"
                    . " SELECT event_id, id, code, 1, 'Teszt' FROM %i WHERE event_id = %d AND kind = 'manual_payment'",
                    $wpdb->prefix . 'kalaka_payment_notes',
                    $wpdb->prefix . 'kalaka_ledger_lines',
                    $event
                ));
            },
            fn (int $event) => (new Ledger())->entriesOf(new RegistrationKey($event, '00A0'))
        );
    }

    public function testTheNotesStayInsideTheirEvent(): void
    {
        $this->assertPerEventCost(
            function (int $event): void {
                global $wpdb;
                for ($line = 1; $line <= 5; $line++) {
                    $wpdb->insert($wpdb->prefix . 'kalaka_payment_notes', [
                        'event_id' => $event,
                        'line_id' => $line,
                        'code' => '00A0',
                        'version' => 1,
                        'note' => 'Teszt',
                    ]);
                }
            },
            fn (int $event) => (new PaymentNoteRepository())->forRegistration(new RegistrationKey($event, '00A0'))
        );
    }
}
