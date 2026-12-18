<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Extras;

use Kalaka\Extras\Api\Extras;
use Kalaka\Extras\Donation\DonationComponent;
use Kalaka\Extras\ExtrasComponent;
use Kalaka\Extras\Module;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\SchemaUpgrader;
use Kalaka\ParticipantFields\Module as ParticipantFieldsModule;
use WP_UnitTestCase;

/**
 * The module's tables and its contributions, now in core. The upgrade test runs `dbDelta`, which commits the
 * harness transaction, so this test case writes nothing else — no event, no field, no run of the money phase
 * (Foundation's RealTableTestCase rule); the extras test case's event would leak to later suites.
 */
final class ExtrasSchemaTest extends WP_UnitTestCase
{
    public function testTheTablesExistAndTheComponentsAndTheNumberFieldAreContributed(): void
    {
        global $wpdb;

        $table = $wpdb->prefix . 'kalaka_extras_charges';
        self::assertSame($table, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)));
        $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'field_key'));
        self::assertSame([], $columns, 'A charge names no field.');
        self::assertSame(
            ['shareable'],
            $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'shareable'))
        );
        self::assertSame(
            ['payer'],
            $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'payer'))
        );
        self::assertSame(
            ['payer_field'],
            $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'payer_field'))
        );
        $donations = $wpdb->prefix . 'kalaka_extras_donations';
        self::assertNull($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $donations)));
        self::assertSame('5', (string) get_option('kalaka_schema_' . (new Module())->id()));
        $ids = array_map(static fn ($component): string => $component->id(), Contributions::current()->feeComponents());
        self::assertContains(ExtrasComponent::ID, $ids);
        self::assertContains(DonationComponent::ID, $ids);
        self::assertNotContains('lunch', $ids);
        self::assertArrayHasKey('kalaka/number-field', Contributions::current()->fieldTypes());
    }

    /**
     * A site at schema 2 (neither `shareable` nor `payer`) upgrades to 5: `dbDelta` adds both columns with their
     * defaults, so no step is needed, and a charge saved before them reads `false` and `participant`. Real table
     * under a prefix of its own, dropped after; creating it commits the harness transaction, so the version
     * option is put back by hand.
     */
    public function testAnUpgradeFromTwoAddsTheShareableAndPayerColumnsWithTheirDefaults(): void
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
            // The version 2 shape, by hand: the same table without `shareable`. The participant fields table is
            // scaffolding, so the read below runs on this prefix.
            dbDelta(str_replace('{prefix}', $wpdb->prefix, <<<'SQL'
CREATE TABLE {prefix}kalaka_extras_charges (
  event_id bigint(20) unsigned NOT NULL,
  charge_key varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  position int(10) unsigned NOT NULL,
  label varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL,
  amount decimal(26,8) NOT NULL,
  currency char(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  version int(10) unsigned NOT NULL,
  PRIMARY KEY  (event_id,charge_key)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci
SQL));
            foreach ((new ParticipantFieldsModule())->schema()->tables as $statement) {
                dbDelta(str_replace('{prefix}', $wpdb->prefix, $statement));
            }
            $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (event_id, charge_key, position, label, amount, currency, version)'
                . " VALUES (1, 'ebed', 0, 'Ebéd', '3500.00000000', 'HUF', 0)",
                $wpdb->prefix . 'kalaka_extras_charges'
            ));
            self::assertSame(
                [],
                $wpdb->get_col($wpdb->prepare(
                    'SHOW COLUMNS FROM %i LIKE %s',
                    $wpdb->prefix . 'kalaka_extras_charges',
                    'shareable'
                ))
            );
            update_option($option, 2);

            $upgrader->upgrade($module);

            self::assertSame(5, (int) get_option($option));
            self::assertSame(
                ['shareable'],
                $wpdb->get_col($wpdb->prepare(
                    'SHOW COLUMNS FROM %i LIKE %s',
                    $wpdb->prefix . 'kalaka_extras_charges',
                    'shareable'
                ))
            );
            self::assertSame(
                ['payer'],
                $wpdb->get_col($wpdb->prepare(
                    'SHOW COLUMNS FROM %i LIKE %s',
                    $wpdb->prefix . 'kalaka_extras_charges',
                    'payer'
                ))
            );
            $charges = (new Extras())->charges(1);
            self::assertCount(1, $charges);
            self::assertSame('ebed', $charges[0]->key);
            self::assertFalse($charges[0]->shareable);
            self::assertSame('participant', $charges[0]->payer);
            self::assertNull($charges[0]->payerField);
        } finally {
            foreach (['kalaka_extras_charges', 'kalaka_participant_fields'] as $table) {
                $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $table));
            }
            $wpdb->prefix = $prefix;
            update_option($option, $version);
        }
    }

    /**
     * A site at schema 4 (no `payer_field`) upgrades to 5 with its charges unchanged: every stored charge
     * reads and shows back exactly as before, with no payer question. Real table under a prefix of its own,
     * dropped after; creating it commits the harness transaction, so the version option is put back by hand.
     */
    public function testAnUpgradeFromFourLeavesEveryChargeUnchangedWithNoPayerQuestion(): void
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
            // The version 4 shape, by hand: the same table without `payer_field`.
            dbDelta(str_replace('{prefix}', $wpdb->prefix, <<<'SQL'
CREATE TABLE {prefix}kalaka_extras_charges (
  event_id bigint(20) unsigned NOT NULL,
  charge_key varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  position int(10) unsigned NOT NULL,
  label varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL,
  amount decimal(26,8) NOT NULL,
  currency char(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  shareable tinyint(1) NOT NULL DEFAULT 0,
  payer varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL DEFAULT 'participant',
  version int(10) unsigned NOT NULL,
  PRIMARY KEY  (event_id,charge_key)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci
SQL));
            foreach ((new ParticipantFieldsModule())->schema()->tables as $statement) {
                dbDelta(str_replace('{prefix}', $wpdb->prefix, $statement));
            }
            $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (event_id, charge_key, position, label, amount, currency, shareable, payer, version)'
                . " VALUES (1, 'emp', 0, 'ÉMP', '20000.00000000', 'HUF', 1, 'participant', 0),"
                . " (1, 'ebed', 1, 'Ebéd', '3500.00000000', 'HUF', 0, 'congregation', 0)",
                $wpdb->prefix . 'kalaka_extras_charges'
            ));
            update_option($option, 4);

            $upgrader->upgrade($module);

            self::assertSame(5, (int) get_option($option));
            // The schema step is safe to run again.
            $step = $module->schema()->steps[5];
            $step();
            $step();

            $charges = (new Extras())->charges(1);
            self::assertCount(2, $charges);
            self::assertSame('emp', $charges[0]->key);
            self::assertSame('ÉMP', $charges[0]->label);
            self::assertSame('20000.00000000', $charges[0]->amount->amount());
            self::assertTrue($charges[0]->shareable);
            self::assertSame('participant', $charges[0]->payer);
            self::assertNull($charges[0]->payerField);
            self::assertSame('ebed', $charges[1]->key);
            self::assertSame('3500.00000000', $charges[1]->amount->amount());
            self::assertFalse($charges[1]->shareable);
            self::assertSame('congregation', $charges[1]->payer);
            self::assertNull($charges[1]->payerField);

            $shown = (new \Kalaka\Extras\ExtrasComponent())->settingsToArray(1);
            self::assertSame([
                'charges' => [
                    [
                        'key' => 'emp',
                        'label' => 'ÉMP',
                        'amount' => '20000',
                        'type' => 'consent',
                        'shareable' => true,
                        'payer' => 'participant',
                    ],
                    [
                        'key' => 'ebed',
                        'label' => 'Ebéd',
                        'amount' => '3500',
                        'type' => 'consent',
                        'shareable' => false,
                        'payer' => 'congregation',
                    ],
                ],
            ], $shown);
        } finally {
            foreach (['kalaka_extras_charges', 'kalaka_participant_fields'] as $table) {
                $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $table));
            }
            $wpdb->prefix = $prefix;
            update_option($option, $version);
        }
    }
}
