<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Share;

use Kalaka\Events\EventRecord;
use Kalaka\Events\EventRepository;
use Kalaka\Extras\Api\Extras;
use Kalaka\Extras\Module as ExtrasModule;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Foundation\Decision\DecisionRules;
use Kalaka\Foundation\Evaluation\EvaluateRegistration;
use Kalaka\Foundation\Evaluation\Evaluation;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Foundation\SchemaUpgrader;
use Kalaka\Ledger\Api\Ledger;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Share\SetShare;
use Kalaka\Tests\Integration\Foundation\AdminProbe;
use Kalaka\Tests\Integration\Foundation\TestClock;
use WP_UnitTestCase;

/**
 * AC1: a schema-3 site with stored charges (a shareable one included) and registrations sharing at `shared` and
 * `full` upgrades to 4 without changing a charge's payer or any per-payer total. The tables live under a prefix
 * of their own and are dropped after; the upgrade runs `dbDelta`, which commits, so the test writes nothing to
 * the site's own tables.
 */
final class ExtrasPayerUpgradeTest extends WP_UnitTestCase
{
    private string $prefix;

    private string $own;

    private int $event;

    private Ledger $ledger;

    private Runner $runner;

    private array $keys = [];

    /** @var array<string, array<string, string>> code => payer => balance before the upgrade */
    private array $before = [];

    private int $lines = 0;

    private int $version = 0;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case and WP-CLI name this hook in snake case
    public function set_up(): void
    {
        parent::set_up();

        global $wpdb;
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);
        $this->prefix = $wpdb->prefix;
        $this->own = $wpdb->prefix . 'upgrade_';
        $wpdb->prefix = $this->own;
        // The schema change commits the harness's transaction; autocommit keeps a later read from starting one
        // the runner would refuse to take its own transaction over.
        $wpdb->query('SET autocommit = 1');
        $this->version = (int) get_option('kalaka_schema_extras');
        ObjectCache::clear();
        $this->createTables();

        $components = new CoreFeeComponents();
        $this->runner = new Runner(
            new TestClock(new \DateTimeImmutable('2026-11-30 08:00:00', new \DateTimeZone('UTC'))),
            false,
            new Evaluation(new DecisionRules(), money: new Materializer($components))
        );
        $this->ledger = new Ledger();

        $this->event = $this->inRun(fn (Context $context): int => (new EventRepository())->upsert(
            new EventRecord('Teszt tábor', currency: Currency::HUF),
            $context
        )->id);
        $this->runner->run(
            new SetShare(),
            ['event_id' => $this->event, 'on' => true],
            new CliActor(null)
        );
        $this->runner->run(
            new \Kalaka\Pricing\SetFixedPrice(),
            ['event_id' => $this->event, 'amount' => '44500', 'currency' => 'HUF'],
            new CliActor(null)
        );

        // The schema-3 charges: a shareable one and a lunch, both the participant's under today's shape.
        $this->insertCharge('emp', 'ÉMP', '20000', true, 0);
        $this->insertCharge('ebed', 'Ebéd', '3500', false, 1);
        $this->insertField('emp', 'kalaka/consent-field', 0);
        $this->insertField('ebed', 'kalaka/consent-field', 1);

        $shared = $this->register('00A0', 'shared', '20000');
        $full = $this->register('00A2', 'full');
        // The lines today's code wrote before the column existed: the share base is 44 500 + the 20 000 ÉMP.
        $this->recordLines($shared, '20000');
        $this->recordLines($full, '64500');

        foreach ($this->keys as $key) {
            $this->before[$key->code] = $this->balances($key);
        }
        $this->lines = $this->lineCount();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook
    public function tear_down(): void
    {
        global $wpdb;
        $tables = $wpdb->get_col(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($this->own) . '%')
        );
        foreach ($tables as $table) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table));
        }
        $wpdb->prefix = $this->prefix;
        update_option('kalaka_schema_extras', $this->version);
        ObjectCache::clear();
        // The harness expects its transaction mode back for the tests that follow.
        $wpdb->query('SET autocommit = 0');

        parent::tear_down();
    }

    public function testASchemaThreeSiteUpgradesWithoutChangingAPayersLineOrATotal(): void
    {
        $upgrader = new SchemaUpgrader();
        $module = new ExtrasModule();
        $option = $upgrader->versionOption($module);
        update_option($option, 3);

        $upgrader->upgrade($module);

        self::assertSame(4, (int) get_option($option));
        $charges = (new Extras())->charges($this->event);
        self::assertCount(2, $charges);
        foreach ($charges as $charge) {
            self::assertSame(Payer::PARTICIPANT, $charge->payer, $charge->key);
        }
        self::assertTrue($charges[0]->shareable || $charges[1]->shareable, 'A shareable charge is stored.');

        // A re-evaluation finds every target already recorded: no line is written.
        foreach ($this->keys as $key) {
            $this->evaluate($key);
        }
        self::assertSame($this->lines, $this->lineCount());
        foreach ($this->keys as $key) {
            self::assertSame($this->before[$key->code], $this->balances($key), $key->code);
        }
    }

    private function createTables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $modules = [
            new \Kalaka\Foundation\Module(),
            new \Kalaka\Events\Module(),
            new \Kalaka\ParticipantFields\Module(),
            new \Kalaka\Forms\Module(),
            new \Kalaka\Assignments\Module(),
            new \Kalaka\Registrations\Module(),
            new \Kalaka\Pricing\Module(),
            new \Kalaka\Ledger\Module(),
            new \Kalaka\Payments\Module(),
            new \Kalaka\Mail\Module(),
            new \Kalaka\Portal\Module(),
            new \Kalaka\Admin\Module(),
            new \Kalaka\Support\Module(),
            new \Kalaka\Aid\Module(),
            new \Kalaka\PriceLadder\Module(),
            new \Kalaka\Share\Module(),
        ];
        foreach ($modules as $module) {
            foreach ($module->schema()->tables as $table) {
                dbDelta(str_replace('{prefix}', $wpdb->prefix, $table));
            }
        }

        // Extras at its version-3 shape, by hand: the same table without `payer`.
        dbDelta(str_replace('{prefix}', $wpdb->prefix, <<<'SQL'
CREATE TABLE {prefix}kalaka_extras_charges (
  event_id bigint(20) unsigned NOT NULL,
  charge_key varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  position int(10) unsigned NOT NULL,
  label varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL,
  amount decimal(26,8) NOT NULL,
  currency char(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  shareable tinyint(1) NOT NULL DEFAULT 0,
  version int(10) unsigned NOT NULL,
  PRIMARY KEY  (event_id,charge_key)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci
SQL));
    }

    private function insertCharge(string $key, string $label, string $amount, bool $shareable, int $position): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_extras_charges', [
            'event_id' => $this->event,
            'charge_key' => $key,
            'position' => $position,
            'label' => $label,
            'amount' => $amount . '.00000000',
            'currency' => 'HUF',
            'shareable' => $shareable ? 1 : 0,
            'version' => 0,
        ]);
    }

    private function insertField(string $key, string $type, int $position): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_participant_fields', [
            'event_id' => $this->event,
            'field_key' => $key,
            'version' => 1,
            'type' => $type,
            'title' => $key,
            'options' => null,
            'settings' => null,
            'source' => 'extension',
            'created_at' => '2026-11-13 08:00:00.000000',
            'updated_at' => '2026-11-13 08:00:00.000000',
            'position' => $position,
            'form_writable' => 1,
            'declared_by' => 'extras',
        ]);
    }

    /**
     * The lines the schema-3 code wrote: the fixed price, the share pair at the share's own X', and the two
     * extras lines (both the participant's under today's shape).
     */
    private function recordLines(RegistrationKey $key, string $share): void
    {
        $this->recordLine($key, 'participant', '44500', 'fixed_price', 'charge:fixed_price:participant:1');
        $this->recordLine($key, 'participant', '-' . $share, 'share', 'charge:share:participant:1');
        $this->recordLine($key, 'congregation', $share, 'share', 'charge:share:congregation:1');
        $this->recordLine($key, 'participant', '20000', 'extras:emp', 'charge:extras:emp:participant:1');
        $this->recordLine($key, 'participant', '3500', 'extras:ebed', 'charge:extras:ebed:participant:1');
    }

    private function recordLine(
        RegistrationKey $key,
        string $payer,
        string $amount,
        string $source,
        string $idempotency,
    ): void {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_ledger_lines', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'kind' => 'charge',
            'payer' => $payer,
            'amount' => $amount,
            'currency' => 'HUF',
            'source_type' => Materializer::SOURCE,
            'source_event_id' => null,
            'source_key' => $source,
            'idempotency_key' => $idempotency,
            'value_date' => null,
            'paid_at' => null,
            'recorded_at' => '2026-11-30 08:00:00.000000',
            'method' => null,
            'correction' => 0,
        ]);
    }

    private function register(string $code, string $mode, ?string $amount = null): RegistrationKey
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_registrations', [
            'event_id' => $this->event,
            'code' => $code,
            'version' => 1,
            'status' => 'registered',
            'secret' => 'secret',
            'created_at' => '2026-11-30 08:00:00.000000',
            'registered_at' => '2026-11-30 08:00:00.000000',
        ]);
        $values = ['share_mode' => $mode, 'emp' => '1', 'ebed' => '1'];
        if ($amount !== null) {
            $values['share_amount'] = $amount;
        }
        foreach ($values as $field => $value) {
            $wpdb->insert($wpdb->prefix . 'kalaka_field_values', [
                'event_id' => $this->event,
                'code' => $code,
                'field_key' => $field,
                'version' => 1,
                'value' => $value,
            ]);
        }
        $key = new RegistrationKey($this->event, $code);
        $this->keys[] = $key;

        return $key;
    }

    private function evaluate(RegistrationKey $key): void
    {
        $this->runner->run(
            new EvaluateRegistration(),
            ['event_id' => $key->eventId, 'code' => $key->code],
            new CliActor(null)
        );
    }

    /** @return array<string, string> payer => balance */
    private function balances(RegistrationKey $key): array
    {
        $balances = $this->ledger->balancesOf($key);
        $pay = [];
        foreach (['participant', 'congregation'] as $payer) {
            $pay[$payer] = $balances->of($payer, Currency::HUF)->amount();
        }

        return $pay;
    }

    private function lineCount(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE event_id = %d',
            $wpdb->prefix . 'kalaka_ledger_lines',
            $this->event
        ));
    }

    private function inRun(\Closure $work): mixed
    {
        $call = new AdminProbe(static fn (array $input, Context $context): mixed => $work($context));

        return $this->runner->run($call, [], new CliActor(null));
    }
}
