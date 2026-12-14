<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Foundation\Periodic;

use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\Module;
use Kalaka\Foundation\Periodic\PeriodicRun;
use WP_UnitTestCase;

/** Foundation's boot wiring of the periodic run (the WP-CLI branch needs WP-CLI, which phpunit does not load). */
final class PeriodicBootTest extends WP_UnitTestCase
{
    public function testBootSchedulesTheRunAndHandsBothHooksTheProductionRun(): void
    {
        remove_all_actions('kalaka_periodic_run');
        remove_all_actions('kalaka_periodic_run_now');
        wp_unschedule_hook('kalaka_periodic_run');
        delete_option(PeriodicRun::LAST_RUN_OPTION);

        (new Module())->boot();

        $event = wp_get_scheduled_event('kalaka_periodic_run');
        self::assertIsObject($event);
        self::assertSame('kalaka_five_minutes', $event->schedule);
        self::assertNotFalse(has_action('kalaka_periodic_run'));
        self::assertNotFalse(has_action('kalaka_periodic_run_now'));

        do_action('kalaka_periodic_run_now');

        self::assertIsString(get_option(PeriodicRun::LAST_RUN_OPTION));
        self::assertFalse(get_option('kalaka_periodic_run.lock'));
    }

    public function testCollectHandsContributedTimeRulesToTheBootsPeriodicRun(): void
    {
        global $wpdb;
        remove_all_actions('kalaka_periodic_run_now');
        wp_unschedule_hook('kalaka_periodic_run_now');
        delete_option(PeriodicRun::LAST_RUN_OPTION);
        delete_option(PeriodicRun::MISSED_OPTION);

        $wpdb->insert($wpdb->prefix . 'kalaka_events', [
            'name' => 'Tábor', 'state' => 'published', 'currency' => 'HUF',
            'is_full' => 0, 'points' => '[]', 'next_point_id' => 1, 'account_mode' => 'off',
        ]);
        $eventId = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'kalaka_registrations', [
            'event_id' => $eventId, 'code' => '00A0', 'version' => 1, 'status' => 'registered',
            'secret' => 'secret-of-00A0', 'created_at' => '2026-11-30 08:00:00.000000',
            'registered_at' => '2026-11-30 08:00:00.000000',
        ]);

        $spy = new SpyTimeRule(
            static fn (\Kalaka\Foundation\Api\Periodic\TimeRuleInput $input): array
                => [new \Kalaka\Registrations\Api\RegistrationKey($input->event->id, '00A0')],
            'spy_rule'
        );
        $contributions = new Contributions();
        $contributions->timeRule($spy);
        $module = new Module();
        $module->boot();
        $module->collect([], $contributions);

        do_action('kalaka_periodic_run_now');

        self::assertSame([$eventId], $spy->askedEvents(), 'The boot\'s PeriodicRun swept with the contributed rule.');
    }
}
