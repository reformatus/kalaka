<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Support\Offers;

use Kalaka\Events\EventRecord;
use Kalaka\Events\EventRepository;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Money\Currency;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Foundation\Decision\DecisionRules;
use Kalaka\Foundation\Evaluation\EvaluateRegistration;
use Kalaka\Foundation\Evaluation\Evaluation;
use Kalaka\Foundation\ObjectCache;
use Kalaka\Foundation\Api\UseCase\Runner as FoundationRunner;
use Kalaka\Foundation\SchemaUpgrader;
use Kalaka\Ledger\Api\Ledger;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Pricing\SetFixedPrice;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Support\Api\Offers;
use Kalaka\Support\Module;
use Kalaka\Tests\Integration\Foundation\AdminProbe;
use Kalaka\Tests\Integration\Foundation\TestClock;
use WP_UnitTestCase;

/**
 * AC1: a site with offers stored before the `automatic` column (a plain one, a limited one, one that must
 * be requested) upgrades from schema 2 to 3 with every offer not automatic, and every registration owing
 * what it owed before. The tables live under a prefix of their own and are dropped after; the upgrade runs
 * `dbDelta`, which commits, so the test writes nothing to the site's own tables.
 */
final class SupportOffersUpgradeTest extends WP_UnitTestCase
{
    private string $prefix;

    private string $own;

    private int $event;

    private FoundationRunner $runner;

    /** @var list<RegistrationKey> */
    private array $keys = [];

    /** @var array<string, string> code => participant balance before the upgrade */
    private array $before = [];

    private int $lines = 0;

    private int $version = 0;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names it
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
        $this->version = (int) get_option('kalaka_schema_support');
        ObjectCache::clear();
        $this->createTables();

        $this->runner = new FoundationRunner(
            new TestClock(new \DateTimeImmutable('2026-11-30 08:00:00', new \DateTimeZone('UTC'))),
            false,
            new Evaluation(new DecisionRules(), money: new Materializer(new CoreFeeComponents()))
        );

        $this->event = $this->inRun(fn (Context $context): int => (new EventRepository())->upsert(
            new EventRecord('Teszt tábor', currency: Currency::HUF),
            $context
        )->id);
        $this->runner->run(
            new SetFixedPrice(),
            ['event_id' => $this->event, 'amount' => '30000', 'currency' => 'HUF'],
            new CliActor(null)
        );

        $this->insertNode(1, 'SYN-1', 'Synthetic Node One');

        // The schema-2 offers: a plain one, a limited one and one that must be requested.
        $this->insertField('sima', 'kalaka/consent-field', 0);
        $this->insertField('keret', 'kalaka/consent-field', 1);
        $this->insertField('egyhazas', 'kalaka/consent-field', 2);
        $this->insertField('egyhazas_answer', 'kalaka/choice-field', 3);
        $this->insertOffer('sima', 0, '4000', 0, null);
        $this->insertOffer('keret', 1, '6000', 0, 5);
        $this->insertOffer('egyhazas', 2, '7000', 1, null);

        $plain = $this->register('00A0', ['sima' => '1']);
        $limited = $this->register('00A2', ['keret' => '1']);
        $this->giveSeat($limited, 'offer.keret');
        $this->register('00A5', ['egyhazas' => '1']);

        foreach ($this->keys as $key) {
            $this->evaluate($key);
            $this->before[$key->code] = $this->balance($key);
        }
        // The plain and the limited offers apply; the requested one awaits its answer and owes the price.
        self::assertSame(
            ['00A0' => '26000.00000000', '00A2' => '24000.00000000', '00A5' => '30000.00000000'],
            $this->before
        );
        $this->lines = $this->lineCount();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names it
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
        update_option('kalaka_schema_support', $this->version);
        ObjectCache::clear();
        // The harness expects its transaction mode back for the tests that follow.
        $wpdb->query('SET autocommit = 0');

        parent::tear_down();
    }

    public function testASchemaTwoSiteUpgradesWithEveryOfferNotAutomaticAndNoAmountChanged(): void
    {
        $upgrader = new SchemaUpgrader();
        $module = new Module();
        $option = $upgrader->versionOption($module);
        update_option($option, 2);

        $upgrader->upgrade($module);

        self::assertSame(3, (int) get_option($option));
        $offers = (new Offers())->offers($this->event);
        self::assertSame(
            ['sima', 'keret', 'egyhazas'],
            array_map(static fn ($offer): string => $offer->key, $offers)
        );
        self::assertSame(
            [false, false, false],
            array_map(static fn ($offer): bool => $offer->automatic, $offers)
        );
        self::assertSame(
            ['4000.00000000', '6000.00000000', '7000.00000000'],
            array_map(static fn ($offer): string => $offer->amount->amount(), $offers)
        );
        self::assertSame(
            [false, false, true],
            array_map(static fn ($offer): bool => $offer->needsRequest, $offers)
        );
        self::assertSame(
            [null, 5, null],
            array_map(static fn ($offer): ?int => $offer->limit, $offers)
        );

        // The schema step is safe to run again.
        $step = $module->schema()->steps[3];
        $step();
        $step();

        // A re-evaluation finds every target already recorded: no line is written, nobody owes otherwise.
        foreach ($this->keys as $key) {
            $this->evaluate($key);
        }
        self::assertSame($this->lines, $this->lineCount());
        foreach ($this->keys as $key) {
            self::assertSame($this->before[$key->code], $this->balance($key), $key->code);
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
            new \Kalaka\Extras\Module(),
            new \Kalaka\Support\Module(),
        ];
        foreach ($modules as $module) {
            foreach ($module->schema()->tables as $table) {
                dbDelta(str_replace('{prefix}', $wpdb->prefix, $table));
            }
        }

        // Support offers at their schema-2 shape, by hand: the same table without `automatic`.
        $wpdb->query($wpdb->prepare('DROP TABLE %i', $wpdb->prefix . 'kalaka_support_offers'));
        dbDelta(str_replace('{prefix}', $wpdb->prefix, <<<'SQL'
CREATE TABLE {prefix}kalaka_support_offers (
  event_id bigint(20) unsigned NOT NULL,
  offer_key varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  position int(10) unsigned NOT NULL,
  label varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci NOT NULL,
  node_id bigint(20) unsigned NOT NULL,
  amount decimal(26,8) NOT NULL,
  currency char(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  needs_request tinyint(1) unsigned NOT NULL,
  seat_limit int(10) unsigned DEFAULT NULL,
  version int(10) unsigned NOT NULL,
  PRIMARY KEY  (event_id,offer_key)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_hungarian_ci
SQL));
    }

    private function insertNode(int $id, string $externalId, string $name): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_support_nodes', [
            'id' => $id,
            'external_id' => $externalId,
            'parent_id' => null,
            'type' => 'Synthetic',
            'name' => $name,
            'aliases' => null,
            'active' => 1,
            'version' => 0,
        ]);
    }

    private function insertOffer(
        string $key,
        int $position,
        string $amount,
        int $request,
        ?int $limit,
    ): void {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_support_offers', [
            'event_id' => $this->event,
            'offer_key' => $key,
            'position' => $position,
            'label' => 'Synthetic ' . $key,
            'node_id' => 1,
            'amount' => $amount . '.00000000',
            'currency' => 'HUF',
            'needs_request' => $request,
            'seat_limit' => $limit,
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
            'declared_by' => 'support',
        ]);
    }

    /** @param array<string, string> $values */
    private function register(string $code, array $values): RegistrationKey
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

    private function giveSeat(RegistrationKey $key, string $pool): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_seats', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'pool' => $pool,
            'version' => 0,
            'taken_at' => '2026-11-30 08:00:00.000000',
            'act' => 'submit',
        ]);
    }

    private function evaluate(RegistrationKey $key): void
    {
        $this->runner->run(
            new EvaluateRegistration(),
            ['event_id' => $key->eventId, 'code' => $key->code],
            new CliActor(null)
        );
    }

    private function balance(RegistrationKey $key): string
    {
        return (new Ledger())->balancesOf($key)->of('participant', Currency::HUF)->amount();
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
