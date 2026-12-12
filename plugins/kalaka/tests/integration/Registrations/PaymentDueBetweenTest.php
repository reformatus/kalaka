<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Registrations;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Tests\Integration\Foundation\PerEventCostTestCase;

/**
 * The one payment-due window read (money.md, "Core money scope"; foundation.md, "Deferred work"): registrations
 * whose due falls in (`from`, `to`], with a nullable `from`; one event's rows only, in two statements.
 */
final class PaymentDueBetweenTest extends PerEventCostTestCase
{
    private const UNTIL = '2026-12-31 00:00:00';

    private function seedEvent(int $event): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_events', [
            'id' => $event,
            'name' => 'Tábor ' . $event,
            'state' => 'draft',
            'currency' => 'HUF',
            'capacity' => null,
            'is_full' => 0,
            'points' => '[]',
            'next_point_id' => 1,
            'payment_due_days' => 7,
            'account_mode' => 'off',
        ]);
        foreach (['00A0' => '2026-11-30 08:00:00', '00B0' => '2026-12-02 08:00:00'] as $code => $at) {
            $wpdb->insert($wpdb->prefix . 'kalaka_registrations', [
                'event_id' => $event,
                'code' => $code,
                'version' => 1,
                'status' => 'registered',
                'secret' => 'secret-' . $event . '-' . $code,
                'created_at' => $at . '.000000',
                'registered_at' => $at . '.000000',
            ]);
        }
        ObjectCache::clear();
    }

    public function testTheWindowCountsBothBoundsAsASinceExclusiveUntilInclusive(): void
    {
        $this->seedEvent(1);
        $event = (new Events())->find(1);
        self::assertNotNull($event);
        $registrations = new Registrations();

        $window = $registrations->paymentDueBetween(
            $event,
            new \DateTimeImmutable('2026-12-07 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-12-08 00:00:00', new \DateTimeZone('UTC'))
        );
        self::assertSame(['00A0'], array_map(static fn ($key): string => $key->code, $window));

        $fromNull = $registrations->paymentDueBetween(
            $event,
            null,
            new \DateTimeImmutable('2026-12-10 00:00:00', new \DateTimeZone('UTC'))
        );
        self::assertSame(['00A0', '00B0'], array_map(static fn ($key): string => $key->code, $fromNull));

        $later = $registrations->paymentDueBetween(
            $event,
            new \DateTimeImmutable('2026-12-08 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-12-10 00:00:00', new \DateTimeZone('UTC'))
        );
        self::assertSame(['00B0'], array_map(static fn ($key): string => $key->code, $later));
    }

    public function testTheReadRunsTwoStatementsWhateverTheRegistrations(): void
    {
        $this->seedEvent(1);
        $event = (new Events())->find(1);
        self::assertNotNull($event);
        wp_timezone();

        $statements = $this->statementsOf(function () use ($event): void {
            (new Registrations())->paymentDueBetween(
                $event,
                null,
                new \DateTimeImmutable(self::UNTIL, new \DateTimeZone('UTC'))
            );
        });

        self::assertCount(2, $statements);
    }

    public function testTheReadStaysInsideItsEvent(): void
    {
        wp_timezone();
        $until = new \DateTimeImmutable(self::UNTIL, new \DateTimeZone('UTC'));
        $this->assertPerEventCost(
            fn (int $event) => $this->seedEvent($event),
            function (int $event) use ($until): array {
                ObjectCache::clear();
                $found = (new Events())->find($event);
                self::assertNotNull($found);

                return (new Registrations())->paymentDueBetween($found, null, $until);
            }
        );
    }

    /** @return list<string> the SELECT statements the database received */
    private function statementsOf(callable $work): array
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
}
