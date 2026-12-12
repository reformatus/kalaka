<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\LateFee;

/**
 * AC12's activation half: upgrading the plugin from nothing writes no ledger line. Its own class, last in the
 * suite: the DDL it does leaves the test transaction's rollback to undo the recreation at the class boundary,
 * which no later test may depend on.
 */
final class LateFeeUpgradeTest extends LateFeeTestCase
{
    public function testUpgradingThePluginWritesNoLedgerLine(): void
    {
        global $wpdb;
        $before = $this->lineCount();
        // The table and its version option go, as on a site that never had the plugin: the upgrade must
        // recreate the table (this fails without it) and still write no ledger line.
        $backup = $wpdb->prefix . 'kalaka_late_fee_settings_bak' . substr(md5((string) wp_rand()), 0, 8);
        $wpdb->query($wpdb->prepare(
            'RENAME TABLE %i TO %i',
            $wpdb->prefix . 'kalaka_late_fee_settings',
            $backup
        ));
        update_option('kalaka_schema_late_fee', 0);
        wp_cache_delete('kalaka_schema_late_fee', 'options');
        wp_cache_delete('alloptions', 'options');
        (new \Kalaka\Foundation\SchemaUpgrader())->upgrade(new \Kalaka\LateFee\Module());
        self::assertSame($wpdb->prefix . 'kalaka_late_fee_settings', $wpdb->get_var($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $wpdb->prefix . 'kalaka_late_fee_settings'
        )), 'The upgrade recreated the table.');
        self::assertSame(1, (int) get_option('kalaka_schema_late_fee'));
        self::assertSame($before, $this->lineCount(), 'Activation writes no ledger line.');
        // The renamed-aside table stays behind under its unique name; the test database is disposable.
    }
}
