<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\LateFee;

use Kalaka\Foundation\SchemaUpgrader;
use Kalaka\LateFee\Module;
use WP_UnitTestCase;

/**
 * AC12's activation half: upgrading the plugin from nothing creates its table and writes no ledger line. It
 * extends the plain WordPress case, so no fixture of its own is committed by the DDL it does.
 */
final class LateFeeUpgradeTest extends WP_UnitTestCase
{
    public function testUpgradingThePluginWritesNoLedgerLine(): void
    {
        global $wpdb;
        // The harness turns CREATE and DROP into temporary-table statements, which `SHOW TABLES` lists only from
        // MariaDB 11.2 on; this upgrade must create a real table.
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);
        // The schema change commits the harness's transaction, so the version written after it must not wait for
        // the rollback at the test's end.
        $wpdb->query('SET autocommit = 1');
        $table = $wpdb->prefix . 'kalaka_late_fee_settings';
        try {
            $lines = $this->lineCount();
            // The table and its version option go, as on a site that never had the plugin.
            $wpdb->query($wpdb->prepare('DROP TABLE %i', $table));
            self::assertNull($this->found($table));
            update_option('kalaka_schema_late_fee', 0);

            (new SchemaUpgrader())->upgrade(new Module());

            self::assertSame($table, $this->found($table), 'The upgrade recreated the table.');
            self::assertSame(1, (int) get_option('kalaka_schema_late_fee'));
            self::assertSame($lines, $this->lineCount(), 'Activation writes no ledger line.');
        } finally {
            // The harness expects its transaction mode back for the tests that follow.
            $wpdb->query('SET autocommit = 0');
        }
    }

    private function found(string $table): ?string
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    }

    private function lineCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $wpdb->prefix . 'kalaka_ledger_lines'));
    }
}
