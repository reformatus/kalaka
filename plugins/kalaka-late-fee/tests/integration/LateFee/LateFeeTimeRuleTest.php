<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\LateFee;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Periodic\TimeRuleInput;
use Kalaka\Foundation\ObjectCache;

/**
 * AC2 and AC9: the `late_fee` time rule names the registrations whose payment due fell in the run's window and
 * leaves out an event without a late fee; the evaluation that follows writes the late record and its line.
 */
final class LateFeeTimeRuleTest extends LateFeeTestCase
{
    public function testTheRuleNamesTheRegistrationsWhoseDueFellInTheWindow(): void
    {
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $key = $this->register('00A0');
        $event = (new Events())->find($this->event);
        self::assertNotNull($event);

        $from = new \DateTimeImmutable('2026-12-07 00:00:00', new \DateTimeZone('UTC'));
        $until = new \DateTimeImmutable('2026-12-08 00:00:00', new \DateTimeZone('UTC'));
        $rule = new \Kalaka\LateFee\LateFeeTimeRule();
        self::assertSame('late_fee', $rule->name());
        self::assertSame(
            [['eventId' => $this->event, 'code' => '00A0']],
            array_map(
                static fn ($named): array => ['eventId' => $named->eventId, 'code' => $named->code],
                $rule->due(new TimeRuleInput($event, $from, $until))
            ),
            'The due 2026-12-07 23:00 is in (12-07 00:00, 12-08 00:00].'
        );
        self::assertSame([], $rule->due(new TimeRuleInput(
            $event,
            new \DateTimeImmutable('2026-12-08 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-12-09 00:00:00', new \DateTimeZone('UTC'))
        )));

        // The run evaluates the named registration in a transaction of its own; the rule and the money write it.
        $this->moveTo('2026-12-08 09:00:00');
        $this->evaluate($key);
        self::assertSame('late', $this->lateState($key));
        self::assertSame('25000', $this->balance($key));
    }

    public function testAnEventWithoutALateFeeHasNoCandidates(): void
    {
        $this->dueDays(7);
        $this->register('00A0');
        $event = (new Events())->find($this->event);
        self::assertNotNull($event);

        self::assertSame([], (new \Kalaka\LateFee\LateFeeTimeRule())->due(new TimeRuleInput(
            $event,
            new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-12-31 00:00:00', new \DateTimeZone('UTC'))
        )));
    }

    public function testTheContributedRuleReadsTheWindowForAPublishedEvent(): void
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'kalaka_events', ['state' => 'published'], ['id' => $this->event]);
        ObjectCache::clear();
        $this->setPrice('20000');
        $this->charge('keses');
        $this->setLateFee('keses');
        $this->dueDays(7);
        $this->register('00A0');
        $event = (new Events())->find($this->event);
        self::assertNotNull($event);

        $rules = [];
        foreach (\Kalaka\Foundation\Api\Module\Contributions::current()->timeRules() as $rule) {
            $rules[$rule->name()] = $rule;
        }
        self::assertArrayHasKey('late_fee', $rules, 'The plugin contributes its rule at boot.');
        self::assertSame(
            ['00A0'],
            array_map(
                static fn ($named): string => $named->code,
                $rules['late_fee']->due(new TimeRuleInput(
                    $event,
                    new \DateTimeImmutable('2026-12-07 00:00:00', new \DateTimeZone('UTC')),
                    new \DateTimeImmutable('2026-12-08 00:00:00', new \DateTimeZone('UTC'))
                ))
            )
        );
    }
}
