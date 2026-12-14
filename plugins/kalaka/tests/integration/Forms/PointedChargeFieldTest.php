<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Admin\Api\AdminAccess;
use Kalaka\Forms\DefinitionCheck;
use Kalaka\Forms\Module;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Module\Contributions;

/**
 * A form field for a charge an extra-charge caller points at (the late fee's charge, owner ruling 2026-12-14):
 * saving it as published is refused on every path, serving it is closed; a draft or a stored definition is not
 * checked. [UNAPPROVED T1532]
 */
final class PointedChargeFieldTest extends FormsTestCase
{
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case names this hook in snake case
    public function set_up(): void
    {
        parent::set_up();

        (new Module())->registerMeta();
        $user = self::factory()->user->create();
        $wpUser = get_userdata($user);
        self::assertInstanceOf(\WP_User::class, $wpUser);
        $wpUser->add_cap(AdminAccess::FULL_ACCESS);
        wp_set_current_user($user);
    }

    private function pointAtKeses(): void
    {
        $with = clone Contributions::current();
        $with->extraChargeCaller(new TestPointedChargeCaller());
        Contributions::record($with);
    }

    /** @param array<string, mixed> $params */
    private function rest(array $params): \WP_REST_Response
    {
        $request = new \WP_REST_Request('POST', '/wp/v2/kalaka_form');
        $request->set_body_params($params);
        $response = rest_do_request($request);
        self::assertInstanceOf(\WP_REST_Response::class, $response);

        return $response;
    }

    private function pointedField(): string
    {
        return $this->field('consent', 'keses');
    }

    public function testAPublishedSaveHoldingThePointedFieldIsRefusedOnRest(): void
    {
        $this->pointAtKeses();
        $event = $this->create();

        $response = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields() . $this->pointedField(),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);

        self::assertSame(400, $response->get_status());
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame(
            'Az űrlapot így nem lehet menteni: az egyik mezője a késedelmi díjnak megadott díjtételt állítja be'
            . ' („keses”). A késedelmi díjat a rendszer számítja fel, űrlapon nem választható.',
            $data['message'] ?? null
        );
        self::assertSame([], get_posts(['post_type' => 'kalaka_form', 'post_status' => 'any']));
    }

    public function testADraftSaveHoldingThePointedFieldIsAllowed(): void
    {
        $this->pointAtKeses();
        $event = $this->create();

        $response = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'draft',
            'content' => $this->slotFields() . $this->pointedField(),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);

        self::assertSame(201, $response->get_status());
    }

    public function testANonRestSaveHoldingThePointedFieldIsVetoed(): void
    {
        $this->pointAtKeses();
        $event = $this->create();
        $made = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields(),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);
        $data = $made->get_data();
        self::assertIsArray($data);
        $id = (int) $data['id'];
        $stored = (string) get_post_field('post_content', $id);

        wp_update_post(['ID' => $id, 'post_content' => $this->slotFields() . $this->pointedField()]);

        self::assertSame($stored, (string) get_post_field('post_content', $id), 'The vetoed save wrote nothing.');
        self::assertStringContainsString(
            'késedelmi díjnak megadott díjtételt',
            (string) get_transient(DefinitionCheck::NOTICE . get_current_user_id())
        );
    }

    public function testAnAdditionalFormHoldingThePointedFieldIsRefused(): void
    {
        $this->pointAtKeses();
        $event = $this->create();

        $response = $this->rest([
            'title' => 'Munkatárs',
            'status' => 'publish',
            'content' => $this->pointedField(),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'additional'],
        ]);

        self::assertSame(400, $response->get_status());
    }

    public function testAFieldInsideABranchOrHiddenIsCaught(): void
    {
        $this->pointAtKeses();
        $event = $this->create();
        $branch = '<!-- wp:kalaka/if '
            . wp_json_encode(['condition' => ['match' => 'all', 'items' => [
                ['key' => 'gate', 'operator' => 'equals', 'value' => 'yes'],
            ]]])
            . ' -->' . $this->pointedField() . '<!-- /wp:kalaka/if -->';

        $branched = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields() . $this->field('text', 'gate') . $branch,
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);
        self::assertSame(400, $branched->get_status(), 'A branched pointed field is refused.');

        $hidden = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields() . $this->field('consent', 'keses', ['hidden' => true]),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);
        self::assertSame(400, $hidden->get_status(), 'A hidden pointed field is refused.');
    }

    public function testAServedFormHoldingThePointedFieldIsClosedButAStoredDefinitionReads(): void
    {
        $this->pointAtKeses();
        $event = $this->create();
        $id = $this->insertForm(
            $this->slotFields() . $this->pointedField(),
            ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration']
        );
        $form = $this->readForm($id);

        // The stored definition (a mail's read) is not checked.
        self::assertNotNull($this->forms->definition($form));

        try {
            $this->forms->definition($form, serving: true);
            self::fail('The served form holding the pointed field should be closed.');
        } catch (SystemFailure $failure) {
            self::assertStringContainsString('pointed_charge_field keses', $failure->getMessage());
        }
    }

    public function testAnEventWithoutAPointedChargeIsUnaffected(): void
    {
        $event = $this->create();

        $response = $this->rest([
            'title' => 'Regisztráció',
            'status' => 'publish',
            'content' => $this->slotFields() . $this->pointedField(),
            'meta' => ['kalaka_event_id' => $event, 'kalaka_placement' => 'registration'],
        ]);

        self::assertSame(201, $response->get_status());
    }
}
