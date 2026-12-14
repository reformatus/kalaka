<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Mail;

use Kalaka\Foundation\SchemaUpgrader;
use Kalaka\Mail\Module;
use WP_UnitTestCase;

/**
 * AC7: a site upgraded from mail schema 5 keeps every mail setting and queues nothing new. The upgrade
 * adds `kalaka_reminders` only; the stored action-mail rows stand as they were and no delivery appears.
 */
final class ReminderUpgradeTest extends WP_UnitTestCase
{
    public function testUpgradingFromSchema5AddsTheRemindersTableOnly(): void
    {
        global $wpdb;
        // The harness turns CREATE and DROP into temporary-table statements, which `SHOW TABLES` lists only
        // from MariaDB 11.2 on; this upgrade must create a real table.
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);
        // The schema change commits the harness's transaction, so the version written after it must not
        // wait for the rollback at the test's end.
        $wpdb->query('SET autocommit = 1');
        $table = $wpdb->prefix . 'kalaka_reminders';
        try {
            $wpdb->insert($wpdb->prefix . 'kalaka_action_mails', [
                'event_id' => 4242,
                'mail' => 'registered',
                'version' => 3,
                'enabled' => 1,
                'body_id' => null,
            ]);
            $deliveries = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}kalaka_deliveries");

            $wpdb->query($wpdb->prepare('DROP TABLE %i', $table));
            self::assertNull($this->found($table));
            update_option('kalaka_schema_mail', 5);

            (new SchemaUpgrader())->upgrade(new Module());

            self::assertSame($table, $this->found($table), 'The upgrade created the reminders table.');
            self::assertSame(6, (int) get_option('kalaka_schema_mail'));
            self::assertSame(
                ['registered', '3', '1'],
                array_values($wpdb->get_row(
                    "SELECT mail, version, enabled FROM {$wpdb->prefix}kalaka_action_mails WHERE event_id = 4242",
                    ARRAY_A
                ) ?? [])
            );
            self::assertSame(
                $deliveries,
                (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}kalaka_deliveries"),
                'The upgrade queued nothing.'
            );
            self::assertSame(
                0,
                (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}kalaka_reminders"),
                'No moments row was invented: the default stands on read.'
            );
        } finally {
            $wpdb->delete($wpdb->prefix . 'kalaka_action_mails', ['event_id' => 4242]);
            $wpdb->query('SET autocommit = 0');
        }
    }

    private function found(string $table): ?string
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    }
}
