<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Events;

use Kalaka\Events\Module;
use Kalaka\Foundation\Api\LoadState;
use Kalaka\Foundation\SchemaUpgrader;
use WP_UnitTestCase;

/** AC1: the events table. The index comparison of every module's schema is AuditSchemaTest's. */
final class EventsSchemaTest extends WP_UnitTestCase
{
    public function testTheTableExistsWithItsColumnsAndTheDeclaredCollation(): void
    {
        global $wpdb;

        self::assertSame(6, (int) get_option('kalaka_schema_events'));
        self::assertSame([], LoadState::current()->failures);

        $name = $wpdb->prefix . 'kalaka_events';
        self::assertSame('utf8mb4_hungarian_ci', $wpdb->get_var($wpdb->prepare(
            'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $name
        )));

        $columns = $wpdb->get_results($wpdb->prepare(
            'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME'
            . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s'
            . ' ORDER BY ORDINAL_POSITION',
            $name
        ), ARRAY_A);
        self::assertIsArray($columns);

        $declared = [];
        foreach ($columns as $column) {
            $declared[$column['COLUMN_NAME']] = $column['COLUMN_TYPE']
                . ($column['IS_NULLABLE'] === 'YES' ? ' null' : '');
            if ($column['CHARACTER_SET_NAME'] !== null) {
                self::assertSame('utf8mb4', $column['CHARACTER_SET_NAME'], $column['COLUMN_NAME']);
                self::assertSame(
                    $column['COLUMN_NAME'] === 'currency' ? 'utf8mb4_nopad_bin' : 'utf8mb4_hungarian_ci',
                    $column['COLLATION_NAME'],
                    $column['COLUMN_NAME']
                );
            }
        }

        self::assertSame(
            [
                'id' => 'bigint(20) unsigned',
                'version' => 'int(10) unsigned',
                'name' => 'varchar(191)',
                'state' => 'varchar(20)',
                'currency' => 'char(3)',
                'capacity' => 'int(10) unsigned null',
                'is_full' => 'tinyint(1)',
                'registration_opens_at' => 'datetime(6) null',
                'registration_closes_at' => 'datetime(6) null',
                'starts_at' => 'datetime(6) null',
                'ends_at' => 'datetime(6) null',
                'points' => 'longtext',
                'next_point_id' => 'int(10) unsigned',
                'archived_at' => 'datetime(6) null',
                'transfer_beneficiary' => 'varchar(191) null',
                'transfer_account' => 'varchar(64) null',
                'transfer_reference_prefix' => 'varchar(32) null',
                'payment_due_days' => 'smallint(5) unsigned null',
                'account_mode' => 'varchar(10)',
                'status_page_post_id' => 'bigint(20) unsigned null',
                'login_redirect_page_id' => 'bigint(20) unsigned null',
            ],
            $declared
        );
    }

    /**
     * A site at schema 5 (no `login_redirect_page_id`) upgrades to 6: `dbDelta` adds the nullable column and
     * the row keeps its values, so no step is needed. Real table under a prefix of its own, dropped after;
     * creating it commits the harness transaction, so the version option is put back by hand.
     */
    public function testAnUpgradeFromFiveAddsTheLoginRedirectPageColumnAndKeepsTheRow(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);

        $module = new Module();
        $upgrader = new SchemaUpgrader();
        $option = $upgrader->versionOption($module);
        $version = (int) get_option($option);
        $prefix = $wpdb->prefix;
        $wpdb->prefix = $prefix . 'upgrade_';
        try {
            // The version 5 shape, by hand: the same table without `login_redirect_page_id`.
            dbDelta(str_replace('{prefix}', $wpdb->prefix, <<<'SQL'
CREATE TABLE {prefix}kalaka_events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  version int(10) unsigned NOT NULL,
  name varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL,
  state varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL,
  currency char(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  capacity int(10) unsigned DEFAULT NULL,
  is_full tinyint(1) NOT NULL DEFAULT 0,
  registration_opens_at datetime(6) DEFAULT NULL,
  registration_closes_at datetime(6) DEFAULT NULL,
  starts_at datetime(6) DEFAULT NULL,
  ends_at datetime(6) DEFAULT NULL,
  points longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL,
  next_point_id int(10) unsigned NOT NULL DEFAULT 1,
  archived_at datetime(6) DEFAULT NULL,
  transfer_beneficiary varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci DEFAULT NULL,
  transfer_account varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci DEFAULT NULL,
  transfer_reference_prefix varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci DEFAULT NULL,
  payment_due_days smallint(5) unsigned DEFAULT NULL,
  account_mode varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL DEFAULT 'off',
  status_page_post_id bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY state (state)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci
SQL));
            $wpdb->query($wpdb->prepare(
                "INSERT INTO %i (id, version, name, state, currency, capacity, points)"
                . " VALUES (1, 3, 'Tábor', 'published', 'HUF', 41, '[]')",
                $wpdb->prefix . 'kalaka_events'
            ));
            self::assertSame(
                [],
                $wpdb->get_col($wpdb->prepare(
                    'SHOW COLUMNS FROM %i LIKE %s',
                    $wpdb->prefix . 'kalaka_events',
                    'login_redirect_page_id'
                ))
            );
            update_option($option, 5);

            $upgrader->upgrade($module);

            self::assertSame(6, (int) get_option($option));
            self::assertSame(
                ['login_redirect_page_id'],
                $wpdb->get_col($wpdb->prepare(
                    'SHOW COLUMNS FROM %i LIKE %s',
                    $wpdb->prefix . 'kalaka_events',
                    'login_redirect_page_id'
                ))
            );
            self::assertSame(
                ['name' => 'Tábor', 'capacity' => '41', 'login_redirect_page_id' => null],
                $wpdb->get_row($wpdb->prepare(
                    'SELECT name, capacity, login_redirect_page_id FROM %i WHERE id = 1',
                    $wpdb->prefix . 'kalaka_events'
                ), ARRAY_A)
            );
        } finally {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'kalaka_events'));
            $wpdb->prefix = $prefix;
            update_option($option, $version);
        }
    }
}
