<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Support\Admin;

use Kalaka\Admin\Api\Access;
use Kalaka\Admin\View\SaveView;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Support\Directory\SaveDirectoryNode;
use Kalaka\Support\Picker\CongregationFieldType;
use Kalaka\Support\Picker\PickedNodes;
use Kalaka\Tests\Integration\Admin\GrantTestCase;

/**
 * Issue 387: the grid's rows payload shows a path field's value text (the congregation's live name, as
 * the detail panel shows it), never the stored JSON snapshot or bare id; every other column keeps its
 * stored value, and a view that does not list the column does not get it. The directory is synthetic.
 */
final class GridCongregationTest extends GrantTestCase
{
    private int $event;

    /** @var array<string, int> the node ids by external ID */
    private array $ids = [];

    private Runner $production;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WordPress names this hook in snake case
    public function set_up(): void
    {
        parent::set_up();

        $this->event = $this->createEvent();
        $this->node('ROOT', null, 'Egyház', 'Teszt Egyház');
        $this->node('D1', 'ROOT', 'Egyházkerület', 'Északi Teszt Egyházkerület');
        $this->node('D1-A', 'D1', 'Egyházmegye', 'Budai Teszt Egyházmegye');
        $this->node('D1-A-1', 'D1-A', 'Gyülekezet', 'Óbudai Teszt Gyülekezet');
        $this->node('D1-A-2', 'D1-A', 'Gyülekezet', 'Ottó Teszt');
        $this->node('D1-A-3', 'D1-A', 'Gyülekezet', 'Öröm Teszt');

        $this->declareField('gyulekezet', CongregationFieldType::BLOCK_NAME, 'Gyülekezet', 1);
        $this->declareField('note', 'kalaka/text-field', 'Megjegyzés', 2);

        // A snapshot answer, a bare-id (old) answer, a snapshot of a node deactivated afterwards, none.
        $this->addRegistration($this->event, '00A0');
        $this->addValue($this->event, '00A0', 'gyulekezet', $this->snapshot('D1-A-1'));
        $this->addValue($this->event, '00A0', 'note', 'Megjegyzés A');
        $this->addRegistration($this->event, '00A2');
        $this->addValue($this->event, '00A2', 'gyulekezet', (string) $this->ids['D1-A-2']);
        $this->addRegistration($this->event, '00A5');
        $this->addValue($this->event, '00A5', 'gyulekezet', $this->snapshot('D1-A-3'));
        $this->addRegistration($this->event, '00A8');
        $this->addValue($this->event, '00A8', 'note', 'Megjegyzés B');

        $this->node('D1-A-3', 'D1-A', 'Gyülekezet', 'Öröm Teszt', false);

        wp_set_current_user($this->admin->userId);
        // The routes run the production runner; it joins the harness's open transaction here.
        $this->production = Runner::current();
        Runner::publish($this->runner);
        Access::forget();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WordPress names this hook in snake case
    public function tear_down(): void
    {
        Runner::publish($this->production);
        wp_set_current_user(0);
        Access::forget();

        parent::tear_down();
    }

    private function node(string $externalId, ?string $parent, string $type, string $name, bool $active = true): void
    {
        $result = $this->exec(new SaveDirectoryNode(), [
            'external_id' => $externalId,
            'parent_external_id' => $parent,
            'type' => $type,
            'name' => $name,
            'aliases' => [],
            'active' => $active,
        ]);
        self::assertIsArray($result);
        $this->ids[$externalId] = (int) $result['id'];
    }

    private function declareField(string $key, string $type, string $title, int $position): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_participant_fields', [
            'event_id' => $this->event,
            'field_key' => $key,
            'version' => 1,
            'type' => $type,
            'title' => $title,
            'options' => null,
            'source' => 'form',
            'retired_at' => null,
            'created_at' => '2026-11-01 07:00:00.000000',
            'updated_at' => '2026-11-01 07:00:00.000000',
            'position' => $position,
            'form_writable' => 1,
        ]);
    }

    private function snapshot(string $leaf): string
    {
        $id = $this->ids[$leaf];

        return CongregationFieldType::encode($id, (new PickedNodes())->path($id));
    }

    /** @return array<string, array<string, mixed>> the rows payload by registration code */
    private function gridRows(string $route): array
    {
        $request = new \WP_REST_Request('GET', '/kalaka-admin/v1/events/' . $this->event . $route);
        $response = rest_do_request($request);
        self::assertInstanceOf(\WP_REST_Response::class, $response);
        self::assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
        $byCode = [];
        foreach ((array) $response->get_data() as $row) {
            $row = (array) $row;
            $byCode[(string) $row['key']] = (array) $row['values'];
        }

        return $byCode;
    }

    public function testTheRowsPayloadShowsTheCongregationsLiveName(): void
    {
        $rows = $this->gridRows('/views/0/rows');

        // The snapshot answer and the bare-id answer show the leaf's name, not the stored string.
        self::assertSame('Óbudai Teszt Gyülekezet', $rows['00A0']['field:gyulekezet']);
        self::assertSame('Ottó Teszt', $rows['00A2']['field:gyulekezet']);
        // A deactivated node's snapshot still shows its name.
        self::assertSame('Öröm Teszt', $rows['00A5']['field:gyulekezet']);
        // No answer stays no answer, and a plain text field's value is unchanged.
        self::assertNull($rows['00A8']['field:gyulekezet']);
        self::assertSame('Megjegyzés A', $rows['00A0']['field:note']);
        self::assertSame('Megjegyzés B', $rows['00A8']['field:note']);
    }

    public function testAViewThatDoesNotListTheColumnDoesNotGetIt(): void
    {
        $view = $this->exec(new SaveView(), [
            'event_id' => $this->event,
            'name' => 'Jegyzet nélküli',
            'filter' => [],
            'columns' => [
                ['column' => 'code', 'write' => false],
                ['column' => 'field:note', 'write' => false],
            ],
        ]);
        self::assertIsInt($view);

        $rows = $this->gridRows('/views/' . $view . '/rows');

        self::assertArrayNotHasKey('field:gyulekezet', $rows['00A0']);
        self::assertSame('Megjegyzés A', $rows['00A0']['field:note']);
    }
}
